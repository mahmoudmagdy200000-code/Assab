<?php

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AssetDraft;
use Modules\Admin\Services\AssetDraftService;
use Modules\BranchManagers\Models\BranchManager;
use Modules\BrandOwner\Models\BrandOwner;
use Modules\FixedAssets\Services\ReceiveAssetsService;
use Modules\FixedAssets\Services\TransferDisposalService;
use Tests\Support\FixedAssetsMysqlTestDatabase;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

try {
    FixedAssetsMysqlTestDatabase::assertIsolated();
    $operation = $argv[1];
    $actorId = $argv[2];
    $id = $argv[3];
    $payload = json_decode(base64_decode($argv[4], true), true, flags: JSON_THROW_ON_ERROR);
    $connectionId = DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
    fwrite(STDOUT, "CONNECTION_ID={$connectionId}\n");
    fflush(STDOUT);

    if ($operation === 'custody') {
        Sanctum::actingAs(AsabUser::findOrFail($actorId));
        $kernel = app(Kernel::class);
        $request = Request::create("/api/v1/accountant/assets/{$id}/custody-transfer", 'POST', $payload, server: [
            'HTTP_ACCEPT' => 'application/json',
        ]);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        if ($response->getStatusCode() !== 201) {
            throw new RuntimeException('Unexpected custody response: '.$response->getContent());
        }
        $result = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR)['id'];
    } elseif (in_array($operation, ['asset_incident_decide', 'handover_incident_decide'], true)) {
        Sanctum::actingAs(BrandOwner::findOrFail($actorId));
        $kernel = app(Kernel::class);
        $source = $operation === 'asset_incident_decide' ? 'modification' : 'handover-reports';
        $request = Request::create("/api/brand-owner/fixed-assets/requests/{$source}/{$id}/incident-decision",
            'POST', $payload, server: ['HTTP_ACCEPT' => 'application/json']);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $result = $response->getStatusCode().':'.($body['data']['decision'] ?? $body['errors']['code'] ?? 'missing');
    } elseif ($operation === 'handover_approve_all') {
        Sanctum::actingAs(BranchManager::findOrFail($actorId));
        $kernel = app(Kernel::class);
        $request = Request::create("/api/v1/branch-manager/fixed-assets/handover/sessions/{$id}/approve-all",
            'POST', server: ['HTTP_ACCEPT' => 'application/json']);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $result = (string) $response->getStatusCode();
    } elseif ($operation === 'transfer') {
        app(TransferDisposalService::class)->create($payload, BranchManager::findOrFail($actorId));
        $result = 'created';
    } elseif ($operation === 'receipt') {
        $result = app(ReceiveAssetsService::class)->confirmSingle(
            $id, 'from_branch', $payload, BranchManager::findOrFail($actorId),
        )['session_id'];
    } elseif ($operation === 'asset_draft_confirm') {
        $result = count(app(AssetDraftService::class)->confirm(AssetDraft::findOrFail($id)));
    } elseif ($operation === 'asset_draft_discard') {
        app(AssetDraftService::class)->discard(AssetDraft::findOrFail($id));
        $result = 'discarded';
    } elseif ($operation === 'asset_import_confirm') {
        Sanctum::actingAs(AsabUser::findOrFail($actorId));
        $kernel = app(Kernel::class);
        $request = Request::create(
            "/api/v1/accountant/assets/import/{$id}/confirm",
            'POST',
            ['selectedRowIds' => $payload['rows']],
            files: ['file' => new UploadedFile($payload['file'], 'import.csv', 'text/csv', null, true)],
            server: ['HTTP_ACCEPT' => 'application/json'],
        );
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $result = $response->getStatusCode().':'.($body['error']['code'] ?? $body['createdAssets'][0]['id'] ?? 'missing');
    } elseif ($operation === 'zone_delete') {
        Sanctum::actingAs(BranchManager::findOrFail($actorId));
        $kernel = app(Kernel::class);
        $request = Request::create("/api/v1/branch-manager/fixed-assets/zones/{$id}", 'DELETE', server: [
            'HTTP_ACCEPT' => 'application/json',
        ]);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $result = (string) $response->getStatusCode();
    } elseif ($operation === 'zone_assign') {
        Sanctum::actingAs(BranchManager::findOrFail($actorId));
        $kernel = app(Kernel::class);
        $request = Request::create("/api/v1/branch-manager/fixed-assets/assets/{$id}/settings", 'PATCH', $payload, server: [
            'HTTP_ACCEPT' => 'application/json',
        ]);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $result = (string) $response->getStatusCode();
    } elseif ($operation === 'asset_register') {
        Sanctum::actingAs(BranchManager::findOrFail($actorId));
        $kernel = app(Kernel::class);
        $files = [
            'assetImage' => new UploadedFile($payload['assetImagePath'], 'asset-race.png', 'image/png', null, true),
            'invoiceImage' => new UploadedFile($payload['invoiceImagePath'], 'invoice-race.png', 'image/png', null, true),
        ];
        $request = Request::create('/api/v1/branch-manager/fixed-assets/register', 'POST', [
            'name' => $payload['name'],
            'costHalalas' => $payload['costHalalas'],
            'serial' => $payload['serial'],
        ], files: $files, server: ['HTTP_ACCEPT' => 'application/json']);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        if (! in_array($response->getStatusCode(), [201, 422], true)) {
            throw new RuntimeException('Unexpected asset registration response: '.$response->getContent());
        }
        $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $result = $response->getStatusCode() === 201 ? '201:'.($body['data']['id'] ?? 'missing') : '422';
    } else {
        throw new RuntimeException('Unsupported worker operation.');
    }
    fwrite(STDOUT, "RESULT={$result}\n");
} catch (Throwable $exception) {
    if (in_array($operation ?? '', ['transfer', 'receipt', 'asset_draft_confirm', 'asset_draft_discard'], true)
        && ($exception->getCode() === 409 || ($exception instanceof \Modules\Admin\Exceptions\AsabException && $exception->status === 409))) {
        fwrite(STDOUT, "RESULT=conflict\n");
        exit(0);
    }
    fwrite(STDERR, $exception::class.': '.$exception->getMessage()."\n");
    exit(1);
}
