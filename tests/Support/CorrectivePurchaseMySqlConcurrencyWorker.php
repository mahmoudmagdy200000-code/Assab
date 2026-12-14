<?php

declare(strict_types=1);

// Dedicated worker for the isolated corrective purchase MySQL race test.
// It refuses any database/server other than the explicitly named local test instance.

try {
    require dirname(__DIR__, 2).'/vendor/autoload.php';
    $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
    $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
} catch (\Throwable $e) {
    fwrite(STDERR, 'Worker bootstrap failed: '.get_class($e).': '.$e->getMessage()."\n");
    exit(73);
}

$db = \Illuminate\Support\Facades\DB::connection();
$schema = (string) $db->getDatabaseName();
$host = (string) $db->getConfig('host');
$port = (string) $db->getConfig('port');
$meta = $db->getPdo()->query('SELECT CONNECTION_ID() AS cid, DATABASE() AS db_name, USER() AS db_user, VERSION() AS version, @@default_storage_engine AS engine, @@transaction_isolation AS iso')->fetch(\PDO::FETCH_ASSOC);
if (getenv('PURCHASE_CORRECTIVE_MYSQL_TESTS') !== '1'
    || $db->getDriverName() !== 'mysql'
    || ! in_array($host, ['127.0.0.1', 'localhost'], true)
    || $port !== (string) getenv('PURCHASE_CORRECTIVE_MYSQL_PORT')
    || preg_match('/^assab_corrective_purchase_[a-z0-9]+$/', $schema) !== 1
    || (string) ($meta['db_name'] ?? '') !== $schema
    || preg_match('/^8\.4\.3(?:\b|$)/', (string) ($meta['version'] ?? '')) !== 1
    || stripos((string) ($meta['version'] ?? ''), 'MariaDB') !== false
    || strcasecmp((string) ($meta['engine'] ?? ''), 'InnoDB') !== 0
    || strtoupper((string) ($meta['iso'] ?? '')) !== 'REPEATABLE-READ') {
    fwrite(STDERR, "SAFETY GUARD BLOCKED: Corrective purchase worker refused target '{$host}:{$port}/{$schema}'.\n");
    exit(70);
}

$input = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
$signal = (string) ($input['signal'] ?? '');
if ($signal === '') {
    fwrite(STDERR, "Worker signal path is required.\n");
    exit(71);
}
file_put_contents($signal.'.connected', json_encode([
    'connection_id' => (int) $meta['cid'], 'database' => $schema, 'user' => (string) $meta['db_user'],
    'version' => (string) $meta['version'], 'engine' => (string) $meta['engine'],
    'isolation' => (string) $meta['iso'],
], JSON_THROW_ON_ERROR));

$releaseFile = $input['release'] ?? null;
$wait = static function () use ($signal, $releaseFile): void {
    file_put_contents($signal.'.held', 'held');
    if (! is_string($releaseFile) || $releaseFile === '') {
        return;
    }
    $deadline = microtime(true) + 30.0;
    while (! is_file($releaseFile)) {
        if (microtime(true) >= $deadline) {
            throw new \RuntimeException('Worker barrier timed out waiting for release signal.');
        }
        usleep(10000);
    }
};

if (($input['hold_hook'] ?? null) === 'price_operation_creating') {
    \Modules\Admin\Models\Operation::creating(static function () use ($wait): void {
        $wait();
    });
}

file_put_contents($signal.'.started', 'started');

$server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];
$requestOne = static function (array $step) use ($app, $server): array {
    \Illuminate\Support\Facades\Auth::forgetGuards();
    $kernel = $app->make(\Illuminate\Contracts\Http\Kernel::class);
    $headers = $server + ['HTTP_AUTHORIZATION' => 'Bearer '.(string) $step['token']];
    if (! empty($step['idempotency_key'])) {
        $headers['HTTP_IDEMPOTENCY_KEY'] = (string) $step['idempotency_key'];
    }
    $request = \Illuminate\Http\Request::create(
        (string) $step['uri'], strtoupper((string) ($step['method'] ?? 'POST')),
        [], [], [], $headers, isset($step['payload']) ? json_encode($step['payload'], JSON_THROW_ON_ERROR) : null,
    );
    $started = microtime(true);
    $response = $kernel->handle($request);
    $body = $response->getContent();
    $kernel->terminate($request, $response);
    return [
        'http_status' => $response->getStatusCode(),
        'body' => json_decode($body, true) ?? ['raw' => $body],
        'elapsed_ms' => (int) round((microtime(true) - $started) * 1000),
    ];
};

try {
    $responses = [];
    foreach (($input['steps'] ?? [$input]) as $step) {
        if (isset($step['receipt_from_step'])) {
            $source = $responses[(int) $step['receipt_from_step']]['captured'] ?? null;
            if (! is_array($source) || ! is_string($source['receipt_id'] ?? null)) {
                throw new \RuntimeException('A previous response did not capture a receipt ID.');
            }
            $step['uri'] = str_replace('{receipt:'.(int) $step['receipt_from_step'].'}', $source['receipt_id'], (string) $step['uri']);
        }
        if (isset($step['payload_from_review_step'])) {
            $review = $responses[(int) $step['payload_from_review_step']]['body'] ?? null;
            $source = $responses[(int) ($step['receipt_item_from_step'] ?? -1)]['captured'] ?? null;
            if (! is_array($review) || ! is_string($review['context_hash'] ?? null)
                || ! is_array($source) || ! is_string($source['receipt_item_id'] ?? null)) {
                throw new \RuntimeException('A previous review/receipt response did not provide the requested approval fields.');
            }
            $step['payload']['context_hash'] = $review['context_hash'];
            $step['payload']['receipt_item_ids'] = [$source['receipt_item_id']];
        }
        if (isset($step['payload_from_step'])) {
            $sourceIndex = (int) $step['payload_from_step'];
            $contextHash = $responses[$sourceIndex]['body']['context_hash'] ?? null;
            if (! is_string($contextHash) || $contextHash === '') {
                throw new \RuntimeException('A previous response did not contain the requested context_hash.');
            }
            $step['payload']['context_hash'] = $contextHash;
        }
        $response = $requestOne($step);
        if (isset($step['capture_receipt_order_id']) && $response['http_status'] >= 200 && $response['http_status'] < 300) {
            $receipt = \Illuminate\Support\Facades\DB::table('goods_receipts')
                ->where('purchase_order_id', (string) $step['capture_receipt_order_id'])
                ->orderByDesc('created_at')->orderByDesc('id')->first();
            if (! $receipt) {
                throw new \RuntimeException('A successful receipt-start response created no receipt for its source order.');
            }
            $receiptItemId = \Illuminate\Support\Facades\DB::table('goods_receipt_items')
                ->where('goods_receipt_id', $receipt->id)->orderBy('id')->value('id');
            if (! $receiptItemId) {
                throw new \RuntimeException('A successful receipt-start response created no receipt item.');
            }
            $response['captured'] = ['receipt_id' => (string) $receipt->id, 'receipt_item_id' => (string) $receiptItemId];
        }
        $responses[] = $response;
    }
    echo json_encode([
        'connection_id' => (int) $meta['cid'], 'database' => $schema, 'version' => (string) $meta['version'],
        'engine' => (string) $meta['engine'], 'isolation' => (string) $meta['iso'], 'responses' => $responses,
    ], JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage()."\n".$e->getTraceAsString()."\n");
    exit(72);
}
