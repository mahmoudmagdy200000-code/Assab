<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\BrandOwner\Models\BrandManager;
use Tests\Support\FixedAssetsMysqlTestDatabase;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
FixedAssetsMysqlTestDatabase::assertIsolated();

$actor = BrandManager::findOrFail($argv[1]);
$expenseId = $argv[2];
$revision = (int) $argv[3];
Sanctum::actingAs($actor);
$connection = DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
fwrite(STDOUT, "CONNECTION_ID={$connection}\n");
fflush(STDOUT);
$request = Request::create("/api/brand-owner/expenses/{$expenseId}/reject", 'POST', [
    'reason' => 'Synthetic competing decision',
    'review_revision' => $revision,
], server: ['HTTP_ACCEPT' => 'application/json']);
$kernel = $app->make(Kernel::class);
$response = $kernel->handle($request);
$kernel->terminate($request, $response);
fwrite(STDOUT, 'STATUS='.$response->getStatusCode().PHP_EOL);
