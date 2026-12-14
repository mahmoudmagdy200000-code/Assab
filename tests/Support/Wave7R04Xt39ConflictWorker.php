<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

$input = json_decode((string) base64_decode((string) ($argv[1] ?? ''), true), true, 512, JSON_THROW_ON_ERROR);
$barrier = (string) ($input['barrier'] ?? '');
$name = (string) ($input['name'] ?? 'unknown');
$action = (string) ($input['action'] ?? 'final_approve');
$operationId = (string) ($input['operation_id'] ?? '');
$token = (string) ($input['token'] ?? '');

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';
$consoleKernel = $app->make(\Illuminate\Contracts\Console\Kernel::class);
$consoleKernel->bootstrap();
$compiled = (string) getenv('R17_VIEW_COMPILED_PATH');
if ($compiled !== '' && is_dir($compiled)) {
    $app['config']->set('view.compiled', $compiled);
}
$kernel = $app->make(Kernel::class);

DB::connection()->getPdo();
$connectionId = (int) DB::connection()->getPdo()->query('SELECT CONNECTION_ID()')->fetchColumn();

file_put_contents($barrier.'/'.$name.'.ready', (string) $connectionId);

$deadline = microtime(true) + 60;
while (! is_file($barrier.'/go')) {
    if (microtime(true) >= $deadline) {
        throw new RuntimeException('XT39 worker timed out waiting for go signal.');
    }
    usleep(5000);
}

$uri = $action === 'final_approve'
    ? '/api/v1/company/me/operations/'.$operationId.'/final-approve'
    : '/api/v1/company/me/operations/'.$operationId.'/reject';

$payload = $action === 'reject' ? ['reason' => 'XT39 concurrent conflict reject'] : [];

$request = Request::create(
    $uri,
    'POST',
    [],
    [],
    [],
    [
        'HTTP_ACCEPT' => 'application/json',
        'CONTENT_TYPE' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer '.$token,
    ],
    json_encode($payload, JSON_THROW_ON_ERROR)
);

$response = $kernel->handle($request);
$status = $response->getStatusCode();
$body = json_decode((string) $response->getContent(), true);
$kernel->terminate($request, $response);

file_put_contents($barrier.'/'.$name.'.result.json', json_encode([
    'worker' => $name,
    'action' => $action,
    'connection_id' => $connectionId,
    'status' => $status,
    'body' => $body,
], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
