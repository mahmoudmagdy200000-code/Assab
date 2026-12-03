<?php

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$console = $app->make(Illuminate\Contracts\Console\Kernel::class);
$console->bootstrap();
config(['admin.session_families_enabled' => true]);

$dir = getenv('P02_RACE_DIR');
$worker = getenv('P02_RACE_WORKER');
$token = getenv('P02_RACE_TOKEN');
$connection = DB::connection();
$connectionId = (string) $connection->selectOne('SELECT CONNECTION_ID() AS id')->id;
file_put_contents($dir.'/'.$worker.'.ready', $connectionId);

$deadline = microtime(true) + 30;
while (! is_file($dir.'/start') && microtime(true) < $deadline) {
    usleep(5000);
}
if (! is_file($dir.'/start')) {
    fwrite(STDERR, 'barrier timeout');
    exit(2);
}

$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$request = Illuminate\Http\Request::create('/api/v1/company/invitations/accept', 'POST', [
    'token' => $token, 'name' => 'Concurrent Invite', 'password' => 'synthetic-password-2026',
], [], [], [
    'HTTP_ACCEPT' => 'application/json', 'HTTP_USER_AGENT' => 'batch-b-invitation-race-test',
]);
$response = $kernel->handle($request);
$body = json_decode($response->getContent(), true) ?: [];
echo json_encode([
    'status' => $response->getStatusCode(),
    'error' => $body['error']['code'] ?? null,
    'connection_id' => $connectionId,
]);
$kernel->terminate($request, $response);
