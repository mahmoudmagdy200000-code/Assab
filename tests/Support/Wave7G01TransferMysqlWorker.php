<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

try {
    require dirname(__DIR__, 2).'/vendor/autoload.php';
    $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
    $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
} catch (\Throwable $e) {
    fwrite(STDERR, 'Worker bootstrap failed: '.get_class($e).': '.$e->getMessage().PHP_EOL);
    exit(73);
}

$db = DB::connection();
$schema = (string) $db->getDatabaseName();
$host = (string) $db->getConfig('host');
$port = (string) $db->getConfig('port');
$meta = $db->getPdo()->query('SELECT CONNECTION_ID() AS cid, DATABASE() AS db_name, VERSION() AS version, @@server_uuid AS server_uuid, @@default_storage_engine AS engine, @@transaction_isolation AS iso')->fetch(PDO::FETCH_ASSOC);
if (getenv('G01_WAVE7_MYSQL_TESTS') !== '1'
    || $db->getDriverName() !== 'mysql'
    || $host !== '127.0.0.1'
    || $port !== (string) getenv('G01_WAVE7_MYSQL_PORT')
    || preg_match('/^assab_wave7_g01_[a-z0-9]+$/', $schema) !== 1
    || $schema !== (string) getenv('G01_WAVE7_MYSQL_DATABASE')
    || $schema !== (string) ($meta['db_name'] ?? '')
    || preg_match('/^8\.4\.3(?:\b|$)/', (string) ($meta['version'] ?? '')) !== 1
    || (string) ($meta['server_uuid'] ?? '') !== (string) getenv('G01_WAVE7_MYSQL_SERVER_UUID')
    || strcasecmp((string) ($meta['engine'] ?? ''), 'InnoDB') !== 0
    || strtoupper((string) ($meta['iso'] ?? '')) !== 'REPEATABLE-READ') {
    fwrite(STDERR, "SAFETY GUARD BLOCKED: transfer worker refused target '{$host}:{$port}/{$schema}'.".PHP_EOL);
    exit(70);
}

$input = json_decode($argv[1] ?? '', true, 512, JSON_THROW_ON_ERROR);
$signal = (string) ($input['signal'] ?? '');
$release = (string) ($input['release'] ?? '');
if ($signal === '' || $release === '' || ! is_string($input['token'] ?? null)
    || ! is_array($input['payload'] ?? null) || ! is_string($input['order_id'] ?? null)) {
    fwrite(STDERR, 'Worker inputs are incomplete.'.PHP_EOL);
    exit(71);
}

file_put_contents($signal.'.ready', json_encode([
    'connection_id' => (int) $meta['cid'], 'database' => $schema, 'version' => (string) $meta['version'],
    'server_uuid' => (string) $meta['server_uuid'], 'engine' => (string) $meta['engine'],
    'isolation' => (string) $meta['iso'], 'connected_at_epoch' => microtime(true),
], JSON_THROW_ON_ERROR));
$deadline = microtime(true) + 30;
while (! is_file($release)) {
    if (microtime(true) >= $deadline) {
        fwrite(STDERR, 'Worker timed out waiting on the parent barrier.'.PHP_EOL);
        exit(72);
    }
    usleep(10000);
}
file_put_contents($signal.'.started', json_encode(['request_start_epoch' => microtime(true)], JSON_THROW_ON_ERROR));

try {
    \Illuminate\Support\Facades\Auth::forgetGuards();
    $request = Request::create(
        '/api/v1/purchase/receiving/orders/'.rawurlencode($input['order_id']).'/receive-internal-transfer',
        'POST', [], [], [], [
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$input['token'],
        ], json_encode($input['payload'], JSON_THROW_ON_ERROR),
    );
    $started = microtime(true);
    $kernel = $app->make(Kernel::class);
    $response = $kernel->handle($request);
    $body = json_decode((string) $response->getContent(), true) ?? ['raw' => $response->getContent()];
    $kernel->terminate($request, $response);
    echo json_encode([
        'connection_id' => (int) $meta['cid'], 'database' => $schema, 'server_uuid' => (string) $meta['server_uuid'],
        'http_status' => $response->getStatusCode(), 'body' => $body,
        'request_started_at_epoch' => $started,
        'request_finished_at_epoch' => microtime(true),
        'elapsed_ms' => (int) round((microtime(true) - $started) * 1000),
    ], JSON_THROW_ON_ERROR);
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage().PHP_EOL.$e->getTraceAsString().PHP_EOL);
    exit(74);
}
