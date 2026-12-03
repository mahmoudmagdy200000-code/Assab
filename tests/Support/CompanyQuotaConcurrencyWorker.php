<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$input = json_decode((string) getenv('P15_QUOTA_INPUT'), true, 512, JSON_THROW_ON_ERROR);
$db = \Illuminate\Support\Facades\DB::connection();
if ($db->getDriverName() !== 'mysql'
    || $db->getDatabaseName() !== 'ca_a5_p15_test'
    || $db->getConfig('host') !== '127.0.0.1'
    || (int) $db->getConfig('port') !== 43388) {
    throw new LogicException('Quota concurrency worker requires the disposable P15 MySQL schema.');
}

$barrierDir = (string) getenv('P15_QUOTA_BARRIERS');
$worker = (string) getenv('P15_QUOTA_WORKER');
$signal = static fn (string $name, string $value = 'ready') => file_put_contents($barrierDir.'/'.$worker.'.'.$name, $value);
$wait = static function (string $name) use ($barrierDir, $worker): void {
    $deadline = microtime(true) + 20;
    while (! is_file($barrierDir.'/'.$worker.'.'.$name)) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Quota concurrency barrier timed out.');
        }
        usleep(10000);
    }
};

$db->statement('SET SESSION innodb_lock_wait_timeout = 15');
$connectionId = (int) $db->selectOne('SELECT CONNECTION_ID() AS id')->id;
$signal('connection', (string) $connectionId);
$held = false;
\Illuminate\Support\Facades\DB::listen(function ($query) use (&$held, $input, $signal, $wait): void {
    if ($held || ! str_contains(strtolower($query->sql), 'asab_companies')
        || ! str_contains(strtolower($query->sql), 'for update')) {
        return;
    }
    $held = true;
    if (! empty($input['hold_after_company_lock'])) {
        $signal('held');
        $wait('release');
    }
});

$headers = ['HTTP_ACCEPT' => 'application/json'];
if (! empty($input['bearer'])) {
    $headers['HTTP_AUTHORIZATION'] = 'Bearer '.$input['bearer'];
}
$request = \Illuminate\Http\Request::create($input['path'], 'POST', $input['payload'], [], [], $headers);
$response = app(\Illuminate\Contracts\Http\Kernel::class)->handle($request);
$body = json_decode($response->getContent(), true) ?: [];
$error = $body['code'] ?? $body['errorCode'] ?? data_get($body, 'error.code');
echo json_encode([
    'worker' => $worker,
    'connection_id' => $connectionId,
    'http_status' => $response->getStatusCode(),
    'code' => $error,
], JSON_THROW_ON_ERROR);
