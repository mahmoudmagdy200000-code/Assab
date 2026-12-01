<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyUser;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\BrandOwner\Models\BrandOwner;
use Modules\FixedAssets\Enums\AssetStatus;
use Modules\FixedAssets\Enums\HandoverStatus;
use Modules\FixedAssets\Enums\RequestStatus;
use Modules\FixedAssets\Enums\TransferDisposalKind;
use Modules\FixedAssets\Models\AssetHistoryReport;
use Modules\FixedAssets\Models\Attachment;
use Modules\FixedAssets\Models\FixedAsset;
use Modules\FixedAssets\Models\Handover;
use Modules\FixedAssets\Models\HandoverItem;
use Modules\FixedAssets\Models\ModificationRequest;
use Modules\FixedAssets\Models\TransferDisposalItem;
use Modules\FixedAssets\Models\TransferDisposalRequest;
use Modules\FixedAssets\Services\AttachmentService;
use Modules\FixedAssets\Services\FixedAssetMediaService;
use Modules\FixedAssets\Transformers\AttachmentResource;
use Modules\BrandOwner\Transformers\BrandOwnerFixedAssetsDisposalDetailsResource;
use Modules\BrandOwner\Transformers\BrandOwnerFixedAssetsModificationDetailsResource;
use Modules\BrandOwner\Transformers\BrandOwnerFixedAssetsTransferDetailsResource;
use Modules\FixedAssets\Models\MajorDiscrepancyRequest;
use Tests\Concerns\LinksMobileBrandScope;
use Tests\TestCase;

class FixedAssetsAttachmentSecurityTest extends TestCase
{
    use LinksMobileBrandScope;
    use RefreshDatabase;

    private function createAccountant(string $companyId, array $branchIds): AsabUser
    {
        $user = AsabUser::create([
            'company_id' => $companyId,
            'name' => 'Accountant',
            'email' => fake()->unique()->safeEmail(),
            'password' => 'secret-pass',
            'status' => 'active',
        ]);
        AsabUserRole::create([
            'user_id' => $user->id,
            'role_key' => 'accountant',
            'scope' => 'branch',
            'branch_ids' => $branchIds,
        ]);
        CompanyUser::create([
            'company_id' => $companyId,
            'user_id' => $user->id,
            'role_key' => 'accountant',
            'status' => 'active',
        ]);

        return $user;
    }

    private function createTenantFixture(): array
    {
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();

        $owner = BrandOwner::create([
            'name' => 'Owner A',
            'email' => fake()->unique()->safeEmail(),
            'password' => 'secret-pass',
            'is_active' => true,
            'status' => 'active',
        ]);
        $brand = $this->linkBrandOwner($owner, $branchA, $branchB);
        $company = AsabCompany::findOrFail($brand->company_id);

        $managerA = BranchManager::factory()->create(['branch_id' => $branchA->id]);
        $managerB = BranchManager::factory()->create(['branch_id' => $branchB->id]);

        $accountantA = $this->createAccountant($company->id, [$branchA->id]);
        $accountantB = $this->createAccountant($company->id, [$branchB->id]);

        // Cross-brand branch within same company
        $brand2Branch = Branch::factory()->create(['asab_company_id' => $company->id]);
        $brand2Owner = BrandOwner::create([
            'name' => 'Owner Brand 2',
            'email' => fake()->unique()->safeEmail(),
            'password' => 'secret-pass',
            'is_active' => true,
            'status' => 'active',
        ]);
        $this->linkBrandOwner($brand2Owner, $brand2Branch);
        $brand2Manager = BranchManager::factory()->create(['branch_id' => $brand2Branch->id]);

        // Cross-company branch & owner
        $otherBranch = Branch::factory()->create();
        $otherOwner = BrandOwner::create([
            'name' => 'Owner Other',
            'email' => fake()->unique()->safeEmail(),
            'password' => 'secret-pass',
            'is_active' => true,
            'status' => 'active',
        ]);
        $otherBrand = $this->linkBrandOwner($otherOwner, $otherBranch);
        $otherCompany = AsabCompany::findOrFail($otherBrand->company_id);
        $otherManager = BranchManager::factory()->create(['branch_id' => $otherBranch->id]);

        return compact(
            'company', 'brand', 'branchA', 'branchB',
            'managerA', 'managerB', 'accountantA', 'accountantB',
            'owner', 'brand2Branch', 'brand2Owner', 'brand2Manager',
            'otherCompany', 'otherBrand', 'otherBranch', 'otherOwner', 'otherManager'
        );
    }

    public function test_new_branch_uploads_and_modifications_store_privately_and_enforce_isolation(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $f = $this->createTenantFixture();

        // 1. Branch Manager registers asset -> photo under fixed-assets/assets, invoice under fixed-assets/invoices (both local)
        $this->actingAs($f['managerA'], 'sanctum');
        $reg = $this->post('/api/v1/branch-manager/fixed-assets/register', [
            'name' => 'Espresso Machine',
            'costHalalas' => 250000,
            'quantity' => 3,
            'assetImage' => UploadedFile::fake()->image('espresso.png'),
            'invoiceImage' => UploadedFile::fake()->create('invoice.pdf', 32, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated();

        $asabAssetId = $reg->json('data.id');
        $fixedAssetId = $reg->json('data.fixedAssetId');
        $photoPath = $reg->json('data.attachments.0.path');
        $invoicePath = $reg->json('data.attachments.1.path');

        $this->assertStringStartsWith('fixed-assets/assets/', $photoPath);
        $this->assertStringStartsWith('fixed-assets/invoices/', $invoicePath);
        Storage::disk('local')->assertExists($photoPath);
        Storage::disk('local')->assertExists($invoicePath);
        Storage::disk('public')->assertMissing($photoPath);
        Storage::disk('public')->assertMissing($invoicePath);

        // 2. Accountant in scope can list and download; anonymous & cross-branch accountant cannot
        $this->getJson("/api/v1/accountant/assets/{$asabAssetId}/attachments")->assertUnauthorized();

        $this->actingAs($f['accountantB'], 'sanctum');
        $this->getJson("/api/v1/accountant/assets/{$asabAssetId}/attachments")->assertNotFound();

        $this->actingAs($f['accountantA'], 'sanctum');
        $list = $this->getJson("/api/v1/accountant/assets/{$asabAssetId}/attachments")->assertOk();
        $attId = $list->json('data.0.id');
        $this->get("/api/v1/accountant/assets/{$asabAssetId}/attachments/{$attId}/download")->assertOk();

        $this->actingAs($f['accountantB'], 'sanctum');
        $this->get("/api/v1/accountant/assets/{$asabAssetId}/attachments/{$attId}/download")->assertNotFound();

        // 3. Ordinary (non-incident) modification request stores on 'local' and returns authenticated /evidence URL
        $this->actingAs($f['managerA'], 'sanctum');
        $mod = $this->post('/api/v1/branch-manager/fixed-assets/requests/modifications', [
            'asset_id' => $fixedAssetId,
            'new_status' => 'need_attention',
            'reason' => 'Needs descaling',
            'done_actions' => ['initial_check'],
            'next_action' => 'halt',
            'approval_request_owner_note' => 'Schedule technician',
            'attachment' => UploadedFile::fake()->image('mod.jpg'),
        ], ['Accept' => 'application/json'])->assertCreated();

        $modId = $mod->json('data.id');
        $modRecord = ModificationRequest::with('attachment')->findOrFail($modId);
        Storage::disk('local')->assertExists($modRecord->attachment->path);
        Storage::disk('public')->assertMissing($modRecord->attachment->path);

        $details = $this->getJson("/api/v1/branch-manager/fixed-assets/requests/modifications/{$modId}")->assertOk();
        $evidenceUrl = $details->json('data.modification_details.attachment.url');
        $this->assertStringContainsString("/api/v1/branch-manager/fixed-assets/requests/modifications/{$modId}/evidence", $evidenceUrl);

        // Authorized manager & owner can read; anonymous, cross-branch, cross-brand, and cross-company cannot
        $this->get("/api/v1/branch-manager/fixed-assets/requests/modifications/{$modId}/evidence")->assertOk();

        $this->actingAs($f['managerB'], 'sanctum');
        $this->get("/api/v1/branch-manager/fixed-assets/requests/modifications/{$modId}/evidence")->assertNotFound();

        $this->actingAs($f['owner'], 'sanctum');
        $this->get("/api/brand-owner/fixed-assets/requests/modification/{$modId}/evidence")->assertOk();

        $this->actingAs($f['brand2Owner'], 'sanctum');
        $this->get("/api/brand-owner/fixed-assets/requests/modification/{$modId}/evidence")->assertNotFound();

        $this->actingAs($f['otherOwner'], 'sanctum');
        $this->get("/api/brand-owner/fixed-assets/requests/modification/{$modId}/evidence")->assertNotFound();

        auth()->forgetGuards();
        $this->getJson("/api/v1/branch-manager/fixed-assets/requests/modifications/{$modId}/evidence")->assertUnauthorized();
        $this->getJson("/api/brand-owner/fixed-assets/requests/modification/{$modId}/evidence")->assertUnauthorized();
    }

    public function test_allowlist_display_media_blocks_sensitive_documents_and_expired_urls(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $f = $this->createTenantFixture();

        $assetImagePath = 'fixed-assets/assets/sample-asset.png';
        $legacyPhotoPath = 'fixed-assets/branch-uploads/legacy-asset.png';
        $legacyInvoicePath = 'fixed-assets/branch-uploads/legacy-invoice.pdf';
        Storage::disk('local')->put($assetImagePath, 'png-bytes');
        Storage::disk('local')->put($legacyPhotoPath, 'legacy-photo');
        Storage::disk('local')->put($legacyInvoicePath, 'legacy-invoice');

        FixedAsset::create([
            'branch_id' => $f['branchA']->id,
            'code' => 'LEGACY-IMG',
            'name' => 'Legacy Asset',
            'image' => $legacyPhotoPath,
            'status' => AssetStatus::EXCELLENT,
        ]);

        // Allowlisted display media works when valid and not expired
        $signedUrl = FixedAssetMediaService::displayUrl($assetImagePath);
        $this->assertStringContainsString('/api/v1/fixed-assets/media/', $signedUrl);
        $this->assertStringNotContainsString('/storage/', $signedUrl);
        $this->get($signedUrl)->assertOk();

        // Legacy branch-uploads asset photo works ONLY because it is registered as FixedAsset.image
        $legacyPhotoUrl = FixedAssetMediaService::displayUrl($legacyPhotoPath);
        $this->assertNotSame('', $legacyPhotoUrl);
        $this->get($legacyPhotoUrl)->assertOk();

        // Tampered signature fails with 403
        $this->get($signedUrl.'tamper')->assertForbidden();

        // Unsigned request fails with 403
        $token = rtrim(strtr(base64_encode($assetImagePath), '+/', '-_'), '=');
        $this->get("/api/v1/fixed-assets/media/{$token}")->assertForbidden();

        // Expired URL fails with 403
        Carbon::setTestNow(now()->addMinutes(65));
        try {
            $this->get($signedUrl)->assertForbidden();
        } finally {
            Carbon::setTestNow();
        }

        // All sensitive paths (including legacy handover, reports, visual evidence, documentation photos, invoices) are blocked
        $sensitivePaths = [
            'fixed-assets/invoices/inv.pdf',
            $legacyInvoicePath,
            'fixed-assets/documentation_photo/doc.jpg',
            'fixed-assets/visual_evidence/vis.jpg',
            'fixed-assets/modification_doc/secret.jpg',
            'fixed-assets/handover-evidence/secret.jpg',
            'fixed-assets/handover/legacy-ev.jpg',
            'fixed-assets/reports/history.pdf',
            'fixed-assets/unknown-folder/file.bin',
        ];
        $routeName = \Illuminate\Support\Facades\Route::has('apilocale.fixed-assets.media')
            ? 'apilocale.fixed-assets.media'
            : 'api.fixed-assets.media';

        foreach ($sensitivePaths as $sensitive) {
            Storage::disk('local')->put($sensitive, 'sensitive-bytes');
            $this->assertSame('', FixedAssetMediaService::displayUrl($sensitive), "Expected empty displayUrl for {$sensitive}");
            $this->assertSame('', FixedAssetMediaService::signedUrl($sensitive));
            $this->assertSame('', app(AttachmentService::class)->urlFromPath($sensitive));

            $sensitiveToken = rtrim(strtr(base64_encode($sensitive), '+/', '-_'), '=');
            $forgedSigned = URL::temporarySignedRoute($routeName, now()->addMinutes(10), ['token' => $sensitiveToken]);
            $this->get($forgedSigned)->assertForbidden();
        }

        // AttachmentResource never emits signed/public URLs for sensitive attachments
        $att = new Attachment(['id' => '01a22e84-0000-0000-0000-000000000001', 'kind' => 'visual_evidence', 'file_name' => 'vis.jpg', 'file_type' => 'image/jpeg', 'file_size' => 15, 'path' => 'fixed-assets/visual_evidence/vis.jpg']);
        $this->assertSame('', (new AttachmentResource($att))->toArray(request())['url']);

        // Non-fixed-assets path (e.g. manager avatar) stays on /storage/
        $this->assertStringContainsString('/storage/managers/avatar.jpg', FixedAssetMediaService::displayUrl('managers/avatar.jpg'));

        // Legacy absolute Fixed Assets & Asset Overview URLs MUST NOT bypass classification policy
        $this->assertSame('', FixedAssetMediaService::displayUrl('https://api.example.com/storage/fixed-assets/modification_doc/secret.jpg'));
        $this->assertSame('', FixedAssetMediaService::displayUrl('https://api.example.com/public/storage/fixed-assets/invoices/inv.pdf'));
        $this->assertSame('', FixedAssetMediaService::displayUrl('https://api.example.com/storage/fixed-assets/handover/legacy.jpg'));
        $this->assertSame('', FixedAssetMediaService::displayUrl('https://api.example.com/storage/fixed-assets/reports/report.pdf'));
        $this->assertSame('', FixedAssetMediaService::displayUrl('https://api.example.com/storage/brand-owner/asset-overview/legacy.csv'));

        $upgradedDisplayUrl = FixedAssetMediaService::displayUrl('https://api.example.com/storage/fixed-assets/assets/sample-asset.png');
        $this->assertStringContainsString('/api/v1/fixed-assets/media/', $upgradedDisplayUrl);
        $this->assertStringNotContainsString('/storage/', $upgradedDisplayUrl);
        $this->get($upgradedDisplayUrl)->assertOk();
        $this->assertSame('https://cdn.example.com/managers/avatar.jpg', FixedAssetMediaService::displayUrl('https://cdn.example.com/managers/avatar.jpg'));
    }

    public function test_confidential_reports_disposal_and_transfer_evidence_enforce_resource_scoped_auth(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $f = $this->createTenantFixture();
        $asset = FixedAsset::create([
            'branch_id' => $f['branchA']->id,
            'code' => 'SEC-001',
            'name' => 'Espresso Pro',
            'image' => 'fixed-assets/assets/espresso.png',
            'status' => AssetStatus::EXCELLENT,
        ]);
        Storage::disk('local')->put('fixed-assets/assets/espresso.png', 'img');

        // 1. Confidential History Report requires Branch Manager auth + same branch
        $this->actingAs($f['managerA'], 'sanctum');
        $reportRes = $this->postJson("/api/v1/branch-manager/fixed-assets/assets/{$asset->id}/history/report")->assertCreated();
        $downloadUrl = $reportRes->json('data.data.downloadUrl');
        $reportId = $reportRes->json('data.data.reportId');
        $report = AssetHistoryReport::findOrFail($reportId);

        Storage::disk('local')->assertExists($report->path);
        Storage::disk('public')->assertMissing($report->path);
        $this->assertStringContainsString("/api/v1/branch-manager/fixed-assets/assets/{$asset->id}/history/reports/{$reportId}/download", $downloadUrl);
        $this->assertStringNotContainsString('/storage/', $downloadUrl);

        $this->get($downloadUrl)->assertOk();

        foreach ([$f['managerB'], $f['brand2Manager'], $f['otherManager']] as $foreignManager) {
            $this->actingAs($foreignManager, 'sanctum');
            $this->getJson($downloadUrl)->assertNotFound();
        }
        auth()->forgetGuards();
        $this->getJson($downloadUrl)->assertUnauthorized();

        // 2. Disposal visual evidence & Transfer documentation photo require Branch Manager / Brand Owner auth + scope
        $disposalReq = TransferDisposalRequest::create([
            'kind' => TransferDisposalKind::DISPOSAL->value,
            'branch_id' => $f['branchA']->id,
            'requested_by_id' => $f['managerA']->id,
            'status' => RequestStatus::PENDING->value,
            'disposal_date' => now()->toDateString(),
            'disposal_time' => '10:00',
            'disposal_method' => 'scrap',
        ]);
        $disposalItem = TransferDisposalItem::create([
            'request_id' => $disposalReq->id,
            'asset_id' => $asset->id,
            'disposal_reason' => 'Broken motor',
            'status' => RequestStatus::PENDING->value,
        ]);
        $visPath = 'fixed-assets/visual_evidence/disposal-1.jpg';
        Storage::disk('local')->put($visPath, 'disposal-evidence-bytes');
        Attachment::create([
            'attachable_type' => $disposalItem->getMorphClass(),
            'attachable_id' => $disposalItem->id,
            'kind' => 'visual_evidence',
            'file_name' => 'disposal-1.jpg',
            'file_type' => 'image/jpeg',
            'file_size' => 23,
            'path' => $visPath,
            'uploaded_by_id' => $f['managerA']->id,
            'uploaded_at' => now(),
        ]);

        $this->actingAs($f['managerA'], 'sanctum');
        $bmDisp = $this->getJson("/api/v1/branch-manager/fixed-assets/requests/disposals/{$disposalItem->id}")->assertOk();
        $bmDispEvidenceUrl = $bmDisp->json('data.data.asset.evidence_image_url');
        $this->assertStringContainsString("/api/v1/branch-manager/fixed-assets/requests/disposals/{$disposalItem->id}/evidence", $bmDispEvidenceUrl);
        $this->get($bmDispEvidenceUrl)->assertOk();

        $this->actingAs($f['managerB'], 'sanctum');
        $this->getJson($bmDispEvidenceUrl)->assertNotFound();
        $this->actingAs($f['otherManager'], 'sanctum');
        $this->getJson($bmDispEvidenceUrl)->assertNotFound();

        $this->actingAs($f['owner'], 'sanctum');
        $boDisp = $this->getJson("/api/brand-owner/fixed-assets/requests/disposal-and-external-transfer/{$disposalItem->id}")->assertOk();
        $boDispEvidenceUrl = $boDisp->json('data.asset.evidence_image_url');
        $this->assertStringContainsString("/api/brand-owner/fixed-assets/requests/disposal-and-external-transfer/{$disposalItem->id}/evidence", $boDispEvidenceUrl);
        $this->assertStringNotContainsString('/storage/', (string) $boDisp->json('data.asset.image_url'));
        $this->get($boDispEvidenceUrl)->assertOk();

        // Cross-brand and cross-company owners blocked from both details and evidence
        foreach ([$f['brand2Owner'], $f['otherOwner']] as $foreignOwner) {
            $this->actingAs($foreignOwner, 'sanctum');
            $this->getJson("/api/brand-owner/fixed-assets/requests/disposal-and-external-transfer/{$disposalItem->id}")->assertNotFound();
            $this->getJson($boDispEvidenceUrl)->assertNotFound();
        }
        auth()->forgetGuards();
        $this->getJson($bmDispEvidenceUrl)->assertUnauthorized();
        $this->getJson($boDispEvidenceUrl)->assertUnauthorized();

        // 3. Transfer documentation photo scoped to source/recipient branch
        $transferReq = TransferDisposalRequest::create([
            'kind' => TransferDisposalKind::TRANSFER_TO_BRANCH->value,
            'branch_id' => $f['branchA']->id,
            'recipient_branch_id' => $f['branchB']->id,
            'requested_by_id' => $f['managerA']->id,
            'status' => RequestStatus::PENDING->value,
        ]);
        $transferItem = TransferDisposalItem::create([
            'request_id' => $transferReq->id,
            'asset_id' => $asset->id,
            'transfer_reason' => 'Rebalance',
            'status' => RequestStatus::PENDING->value,
        ]);
        $docPath = 'fixed-assets/documentation_photo/transfer-1.jpg';
        Storage::disk('local')->put($docPath, 'transfer-doc-bytes');
        Attachment::create([
            'attachable_type' => $transferItem->getMorphClass(),
            'attachable_id' => $transferItem->id,
            'kind' => 'documentation_photo',
            'file_name' => 'transfer-1.jpg',
            'file_type' => 'image/jpeg',
            'file_size' => 18,
            'path' => $docPath,
            'uploaded_by_id' => $f['managerA']->id,
            'uploaded_at' => now(),
        ]);

        $transferEvidenceUrl = "/api/v1/branch-manager/fixed-assets/requests/transfers/{$transferItem->id}/evidence";
        $this->actingAs($f['managerA'], 'sanctum')->get($transferEvidenceUrl)->assertOk();
        $this->actingAs($f['managerB'], 'sanctum')->get($transferEvidenceUrl)->assertOk();
        $this->actingAs($f['brand2Manager'], 'sanctum')->getJson($transferEvidenceUrl)->assertNotFound();
        $this->actingAs($f['otherManager'], 'sanctum')->getJson($transferEvidenceUrl)->assertNotFound();

        // 4. Brand Owner Transfer & Modification transformers never emit /storage/fixed-assets/
        $boTransfer = (new BrandOwnerFixedAssetsTransferDetailsResource($transferItem->load('asset', 'request')))->toArray(request());
        $this->assertStringNotContainsString('/storage/fixed-assets/', $boTransfer['asset']['image_url']);
        $boDispArr = (new BrandOwnerFixedAssetsDisposalDetailsResource($disposalItem->load('asset', 'request', 'visualEvidence')))->toArray(request());
        $this->assertStringNotContainsString('/storage/fixed-assets/', $boDispArr['asset']['image_url']);
    }

    public function test_historical_storage_migration_safe_rollback_idempotency_and_completion_guarantees(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $f = $this->createTenantFixture();
        $asset = FixedAsset::create([
            'branch_id' => $f['branchA']->id,
            'code' => 'HIST-001',
            'name' => 'Legacy Grinder',
            'status' => AssetStatus::EXCELLENT,
        ]);

        // Historical public files, previously private file, new private file, and unrelated module files
        $legacyHandoverPath = 'fixed-assets/handover/legacy-ev.jpg';
        $legacyModPath = 'fixed-assets/modification_doc/legacy-mod.jpg';
        $previouslyPrivatePath = 'fixed-assets/handover-evidence/already-private.jpg';
        $newPrivatePath = 'fixed-assets/invoices/new-inv.pdf';
        $unrelatedExpensePath = 'expenses/2026/receipt-99.pdf';
        $unrelatedPurchasePath = 'purchasing/po-101.pdf';

        Storage::disk('public')->put($legacyHandoverPath, 'handover-bytes-v1');
        Storage::disk('public')->put($legacyModPath, 'mod-bytes-v1');
        Storage::disk('public')->put($unrelatedExpensePath, 'expense-bytes-v1');
        Storage::disk('public')->put($unrelatedPurchasePath, 'purchase-bytes-v1');
        Storage::disk('local')->put($previouslyPrivatePath, 'prev-private-bytes');
        Storage::disk('local')->put($newPrivatePath, 'new-private-bytes');

        $handover = Handover::create([
            'session_code' => 'HSN-HIST-001',
            'branch_id' => $f['branchA']->id,
            'sender_id' => $f['managerA']->id,
            'recipient_type' => $f['managerA']->getMorphClass(),
            'recipient_id' => $f['managerA']->id,
            'status' => HandoverStatus::COMPLETED,
            'note' => 'Historical inspection',
            'started_at' => now()->subDay(),
            'completed_at' => now(),
        ]);
        $handoverItem = HandoverItem::create([
            'handover_id' => $handover->id,
            'asset_id' => $asset->id,
            'asset_name_snapshot' => $asset->name,
            'asset_code_snapshot' => $asset->code,
            'recipient_photo_path' => $legacyHandoverPath,
        ]);

        $mod = ModificationRequest::create([
            'asset_id' => $asset->id,
            'branch_id' => $f['branchA']->id,
            'requested_by_id' => $f['managerA']->id,
            'status' => RequestStatus::PENDING->value,
            'new_status' => 'need_attention',
            'reason' => 'Legacy',
            'next_action' => 'halt',
            'approval_request_owner_note' => 'Legacy note',
        ]);
        Attachment::create([
            'attachable_type' => $mod->getMorphClass(),
            'attachable_id' => $mod->id,
            'kind' => 'modification_doc',
            'file_name' => 'legacy-mod.jpg',
            'file_type' => 'image/jpeg',
            'file_size' => 12,
            'path' => $legacyModPath,
            'uploaded_by_id' => $f['managerA']->id,
            'uploaded_at' => now(),
        ]);

        // Authorized access works BEFORE migration
        $this->actingAs($f['managerA'], 'sanctum');
        $this->get("/api/v1/branch-manager/fixed-assets/handover/sessions/{$handover->id}/items/{$handoverItem->id}/evidence")->assertOk();
        $this->get("/api/v1/branch-manager/fixed-assets/requests/modifications/{$mod->id}/evidence")->assertOk();

        // Dry-run leaves everything untouched
        $this->artisan('fixed-assets:migrate-private-storage --dry-run')->assertSuccessful();
        Storage::disk('public')->assertExists($legacyHandoverPath);
        Storage::disk('local')->assertMissing($legacyHandoverPath);

        // Forward migration moves Fixed Assets files to local, creates manifest & private backups, removes public copies, leaves unrelated modules untouched
        $this->artisan('fixed-assets:migrate-private-storage')->assertSuccessful();
        Storage::disk('local')->assertExists($legacyHandoverPath);
        Storage::disk('local')->assertExists($legacyModPath);
        Storage::disk('local')->assertExists($previouslyPrivatePath);
        Storage::disk('local')->assertExists($newPrivatePath);
        Storage::disk('public')->assertMissing($legacyHandoverPath);
        Storage::disk('public')->assertMissing($legacyModPath);
        Storage::disk('public')->assertMissing($previouslyPrivatePath);
        Storage::disk('public')->assertMissing($newPrivatePath);
        Storage::disk('public')->assertExists($unrelatedExpensePath);
        Storage::disk('public')->assertExists($unrelatedPurchasePath);
        $this->assertSame([], Storage::disk('public')->allFiles('fixed-assets'));
        Storage::disk('local')->assertExists('fixed-assets-migration/manifests/latest.json');

        // Idempotent re-run succeeds with 0 residual public files
        $this->artisan('fixed-assets:migrate-private-storage')->assertSuccessful();

        // Authorized access STILL works AFTER migration
        $this->get("/api/v1/branch-manager/fixed-assets/handover/sessions/{$handover->id}/items/{$handoverItem->id}/evidence")->assertOk();
        $this->get("/api/v1/branch-manager/fixed-assets/requests/modifications/{$mod->id}/evidence")->assertOk();

        // Safe Rollback (S6A-02): NEVER writes anything back to public, never touches prev/new private files, restores corrupted migrated file from private backup
        Storage::disk('local')->delete($legacyModPath);
        Storage::disk('local')->assertMissing($legacyModPath);

        $this->artisan('fixed-assets:migrate-private-storage --rollback')->assertSuccessful();
        Storage::disk('local')->assertExists($legacyModPath);
        $this->assertSame('mod-bytes-v1', Storage::disk('local')->get($legacyModPath));
        $this->assertSame('prev-private-bytes', Storage::disk('local')->get($previouslyPrivatePath));
        $this->assertSame('new-private-bytes', Storage::disk('local')->get($newPrivatePath));
        $this->assertSame([], Storage::disk('public')->allFiles('fixed-assets'));

        // S6A-03: Hash conflict returns nonzero exit code and preserves both files without overwriting
        $conflictPath = 'fixed-assets/modification_doc/conflict.jpg';
        Storage::disk('public')->put($conflictPath, 'public-version');
        Storage::disk('local')->put($conflictPath, 'different-local-version');

        $this->artisan('fixed-assets:migrate-private-storage')->assertExitCode(1);
        $this->assertSame('different-local-version', Storage::disk('local')->get($conflictPath));
        $this->assertSame('public-version', Storage::disk('public')->get($conflictPath));

        // Safe retry after resolving conflict completes cleanly
        Storage::disk('public')->put($conflictPath, 'different-local-version');
        $this->artisan('fixed-assets:migrate-private-storage')->assertSuccessful();
        $this->assertSame([], Storage::disk('public')->allFiles('fixed-assets'));
    }

    public function test_storage_migration_fails_nonzero_on_failed_source_deletion_and_retries_safely(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $path = 'fixed-assets/modification_doc/delete-fail.jpg';
        Storage::disk('public')->put($path, 'delete-fail-bytes');

        $realPublic = Storage::disk('public');
        $failingDeleteDisk = new class($realPublic)
        {
            public function __construct(private readonly mixed $inner) {}

            public function delete($paths): bool
            {
                return false;
            }

            public function __call(string $name, array $arguments): mixed
            {
                return $this->inner->{$name}(...$arguments);
            }
        };

        Storage::set('public', $failingDeleteDisk);
        try {
            $this->artisan('fixed-assets:migrate-private-storage')->assertExitCode(1);
        } finally {
            Storage::set('public', $realPublic);
        }

        // Public copy remained due to failed delete, local copy & backup exist
        Storage::disk('public')->assertExists($path);
        Storage::disk('local')->assertExists($path);

        // Retry with working disk dedupes and completes cleanly with 0 residual public files
        $this->artisan('fixed-assets:migrate-private-storage')->assertSuccessful();
        Storage::disk('public')->assertMissing($path);
        $this->assertSame([], Storage::disk('public')->allFiles('fixed-assets'));
    }

    public function test_brand_owner_asset_overview_is_scoped_and_exports_privately(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $f = $this->createTenantFixture();
        $assetA = FixedAsset::create([
            'branch_id' => $f['branchA']->id,
            'code' => 'OV-A1',
            'name' => 'Alpha Oven',
            'image' => 'fixed-assets/assets/alpha-oven.png',
            'status' => AssetStatus::EXCELLENT,
        ]);
        FixedAsset::create([
            'branch_id' => $f['brand2Branch']->id,
            'code' => 'OV-B2',
            'name' => 'Foreign Brand Fryer',
            'status' => AssetStatus::PROBLEM,
        ]);
        FixedAsset::create([
            'branch_id' => $f['otherBranch']->id,
            'code' => 'OV-X1',
            'name' => 'Foreign Company Fridge',
            'status' => AssetStatus::EXCELLENT,
        ]);

        // Unmapped BrandOwner (no identity map / brand link) must see zero branches and 404 on branch/export
        $unmappedOwner = BrandOwner::create([
            'name' => 'Unmapped Owner',
            'email' => fake()->unique()->safeEmail(),
            'password' => 'secret-pass',
            'is_active' => true,
            'status' => 'active',
        ]);

        $this->actingAs($unmappedOwner, 'sanctum');
        $this->getJson('/api/brand-owner/asset-overview')
            ->assertOk()
            ->assertJsonCount(0, 'data.branches')
            ->assertJsonPath('data.network_statistics.total_assets', 0);
        $this->getJson('/api/brand-owner/asset-overview/performance-summary')
            ->assertOk()
            ->assertJsonPath('data.assets_in_excellent_condition', 0);
        $this->getJson("/api/brand-owner/asset-overview/branch/{$f['branchA']->id}")->assertNotFound();
        $this->postJson('/api/brand-owner/asset-overview/export', [
            'branch_id' => $f['branchA']->id,
            'format' => 'excel',
        ])->assertNotFound();

        // Owner A sees ONLY branchA & branchB (2 branches, 1 asset), never foreign brand/company assets
        $this->actingAs($f['owner'], 'sanctum');
        $ov = $this->getJson('/api/brand-owner/asset-overview')->assertOk();
        $this->assertCount(2, $ov->json('data.branches'));
        $this->assertSame(1, $ov->json('data.network_statistics.total_assets'));
        $this->assertSame(1, $ov->json('data.performance_summary.assets_in_excellent_condition'));

        $this->getJson("/api/brand-owner/asset-overview/branch/{$f['branchA']->id}")
            ->assertOk()
            ->assertJsonPath('data.assets.0.id', $assetA->id);

        // Cross-brand and cross-company owners cannot see branchA
        foreach ([$f['brand2Owner'], $f['otherOwner']] as $foreignOwner) {
            $this->actingAs($foreignOwner, 'sanctum');
            $this->getJson("/api/brand-owner/asset-overview/branch/{$f['branchA']->id}")->assertNotFound();
            $this->postJson('/api/brand-owner/asset-overview/export', [
                'branch_id' => $f['branchA']->id,
                'format' => 'excel',
            ])->assertNotFound();
        }

        // Export writes privately to local disk (never public) and returns authenticated download endpoint
        $this->actingAs($f['owner'], 'sanctum');
        $exportRes = $this->postJson('/api/brand-owner/asset-overview/export', [
            'branch_id' => $f['branchA']->id,
            'format' => 'excel',
        ])->assertOk();

        $downloadUrl = $exportRes->json('data.url');
        $this->assertStringContainsString("/api/brand-owner/asset-overview/branch/{$f['branchA']->id}/export/", $downloadUrl);
        $this->assertStringNotContainsString('/storage/', $downloadUrl);
        $this->assertSame([], Storage::disk('public')->allFiles('brand-owner/asset-overview'));

        $fileName = basename((string) parse_url($downloadUrl, PHP_URL_PATH));
        Storage::disk('local')->assertExists("brand-owner/asset-overview/{$f['branchA']->id}/{$fileName}");

        // Authorized download succeeds with private headers
        $dl = $this->get($downloadUrl)->assertOk();
        $this->assertStringContainsString('Alpha Oven', $dl->streamedContent());

        // Cross-branch URL swap by same owner fails 404; copied URL fails for foreign/unmapped/anonymous/manager
        $swappedUrl = str_replace($f['branchA']->id, $f['branchB']->id, $downloadUrl);
        $this->getJson($swappedUrl)->assertNotFound();

        foreach ([$f['brand2Owner'], $f['otherOwner'], $unmappedOwner] as $unauthorizedOwner) {
            $this->actingAs($unauthorizedOwner, 'sanctum');
            $this->getJson($downloadUrl)->assertNotFound();
        }
        $this->actingAs($f['managerA'], 'sanctum')->getJson($downloadUrl)->assertForbidden();
        auth()->forgetGuards();
        $this->getJson($downloadUrl)->assertUnauthorized();

        // Historical flat asset-overview exports lacking branch UUID directory are migrated privately
        // and DENIED (404) until reconciled, even if their content/name matches the branch name.
        $f['branchA']->update(['name' => 'Main']);
        $f['brand2Branch']->update(['name' => 'Main Street']);
        $f['otherBranch']->update(['name' => 'Main']);

        $legacyFlatOwnedName = 'asset_overview_20261101_000000_legacy.csv';
        $legacyFlatOwnedPath = "brand-owner/asset-overview/{$legacyFlatOwnedName}";
        $legacyFlatOverlappingName = 'asset_overview_20261101_000000_Main.csv';
        $legacyFlatOverlappingPath = "brand-owner/asset-overview/{$legacyFlatOverlappingName}";
        $unrelatedPublic = 'brand-owner/public-logo.png';

        Storage::disk('public')->put($legacyFlatOwnedPath, "Branch,Main\n");
        Storage::disk('public')->put($legacyFlatOverlappingPath, "Branch,Main Street\nForeign content mentioning Main\n");
        Storage::disk('public')->put($unrelatedPublic, 'logo-bytes');

        $this->artisan('fixed-assets:migrate-private-storage')->assertSuccessful();
        Storage::disk('public')->assertMissing($legacyFlatOwnedPath);
        Storage::disk('public')->assertMissing($legacyFlatOverlappingPath);
        Storage::disk('local')->assertExists($legacyFlatOwnedPath);
        Storage::disk('local')->assertExists($legacyFlatOverlappingPath);
        Storage::disk('public')->assertExists($unrelatedPublic);

        // Name-based legacy flat files without trusted branch UUID evidence are retained privately & denied
        $this->actingAs($f['owner'], 'sanctum')
            ->getJson("/api/brand-owner/asset-overview/branch/{$f['branchA']->id}/export/{$legacyFlatOwnedName}")
            ->assertNotFound();
        $this->actingAs($f['owner'], 'sanctum')
            ->getJson("/api/brand-owner/asset-overview/branch/{$f['branchA']->id}/export/{$legacyFlatOverlappingName}")
            ->assertNotFound();

        // Identical branch names ("Main") across different companies cannot access each other's scoped UUID exports
        $this->actingAs($f['otherOwner'], 'sanctum');
        $otherExport = $this->postJson('/api/brand-owner/asset-overview/export', [
            'branch_id' => $f['otherBranch']->id,
            'format' => 'excel',
        ])->assertOk();
        $otherUrl = $otherExport->json('data.url');
        $otherFile = basename((string) parse_url($otherUrl, PHP_URL_PATH));
        $this->get($otherUrl)->assertOk();

        $this->actingAs($f['owner'], 'sanctum');
        $this->getJson($otherUrl)->assertNotFound();
        $this->getJson("/api/brand-owner/asset-overview/branch/{$f['branchA']->id}/export/{$otherFile}")->assertNotFound();
    }

    public function test_migration_manifest_write_failure_preserves_public_originals_and_dry_run_rollback_never_mutates(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $pubPath = 'fixed-assets/modification_doc/durable.jpg';
        $prevPrivate = 'fixed-assets/handover-evidence/untouched.jpg';
        Storage::disk('public')->put($pubPath, 'durable-bytes');
        Storage::disk('local')->put($prevPrivate, 'untouched-bytes');

        // 1. Inject manifest / latest.json write failure -> command fails nonzero and NEVER deletes public original
        $realLocal = Storage::disk('local');
        $failingManifestDisk = new class($realLocal)
        {
            public function __construct(private readonly mixed $inner) {}

            public function put($path, $contents, $options = []): bool
            {
                if (str_contains((string) $path, 'fixed-assets-migration/manifests/')) {
                    return false;
                }

                return $this->inner->put($path, $contents, $options);
            }

            public function __call(string $name, array $arguments): mixed
            {
                return $this->inner->{$name}(...$arguments);
            }
        };

        Storage::set('local', $failingManifestDisk);
        try {
            $this->artisan('fixed-assets:migrate-private-storage')->assertExitCode(1);
        } finally {
            Storage::set('local', $realLocal);
        }

        Storage::disk('public')->assertExists($pubPath);
        $this->assertSame('untouched-bytes', Storage::disk('local')->get($prevPrivate));

        // 2. Simulate interrupted migration ('in_progress' manifest with 'copied_pending_delete' entry)
        $batchId = '20261201000000-interrupted';
        $manifestPath = "fixed-assets-migration/manifests/{$batchId}.json";
        $backupPath = "fixed-assets-migration/backups/{$batchId}/{$pubPath}";
        $hash = hash('sha256', 'durable-bytes');
        Storage::disk('local')->put($backupPath, 'durable-bytes');
        Storage::disk('local')->put($manifestPath, json_encode([
            'batch_id' => $batchId,
            'status' => 'in_progress',
            'entries' => [[
                'path' => $pubPath,
                'status' => 'copied_pending_delete',
                'sha256' => $hash,
                'size' => 13,
                'backup_path' => $backupPath,
                'previously_existed_in_local' => false,
            ]],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        Storage::disk('local')->put('fixed-assets-migration/manifests/latest.json', json_encode([
            'batch_id' => $batchId,
            'manifest_path' => $manifestPath,
            'status' => 'in_progress',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        // Forward retry completes cleanly: dedupes/copies, deletes public, marks manifest completed
        Storage::disk('local')->put($pubPath, 'durable-bytes');
        $this->artisan('fixed-assets:migrate-private-storage')->assertSuccessful();
        Storage::disk('public')->assertMissing($pubPath);
        Storage::disk('local')->assertExists($pubPath);

        // 3. --rollback --dry-run MUST NOT mutate storage or manifest (even if local file is missing)
        $latestMeta = json_decode((string) Storage::disk('local')->get('fixed-assets-migration/manifests/latest.json'), true);
        $activeManifestPath = $latestMeta['manifest_path'];
        $beforeManifest = (string) Storage::disk('local')->get($activeManifestPath);

        Storage::disk('local')->delete($pubPath);
        $this->artisan('fixed-assets:migrate-private-storage --rollback --dry-run')->assertSuccessful();
        Storage::disk('local')->assertMissing($pubPath);
        $this->assertSame($beforeManifest, (string) Storage::disk('local')->get($activeManifestPath));
        $this->assertSame([], Storage::disk('public')->allFiles('fixed-assets'));

        // 4. Actual --rollback restores missing file from backup inside local storage without touching public or prevPrivate
        $this->artisan('fixed-assets:migrate-private-storage --rollback')->assertSuccessful();
        Storage::disk('local')->assertExists($pubPath);
        $this->assertSame('durable-bytes', Storage::disk('local')->get($pubPath));
        $this->assertSame('untouched-bytes', Storage::disk('local')->get($prevPrivate));
        $this->assertSame([], Storage::disk('public')->allFiles('fixed-assets'));

        // 5. Partial failure: latest.json fails specifically on second file after first file succeeds ->
        // first file migrated cleanly, second file preserved on public, nonzero exit, retry completes cleanly
        $file1 = 'fixed-assets/assets/partial-1.png';
        $file2 = 'fixed-assets/assets/partial-2.png';
        Storage::disk('public')->put($file1, 'partial-1-bytes');
        Storage::disk('public')->put($file2, 'partial-2-bytes');

        $latestFailures = new class($realLocal)
        {
            public int $latestWrites = 0;

            public function __construct(private readonly mixed $inner) {}

            public function put($path, $contents, $options = []): bool
            {
                if (str_starts_with((string) $path, 'fixed-assets-migration/manifests/latest.json')) {
                    $this->latestWrites++;
                    // Allow initial manifest + file1 pre/post-delete, fail on file2 pre-delete
                    if ($this->latestWrites >= 4) {
                        return false;
                    }
                }

                return $this->inner->put($path, $contents, $options);
            }

            public function __call(string $name, array $arguments): mixed
            {
                return $this->inner->{$name}(...$arguments);
            }
        };

        Storage::set('local', $latestFailures);
        try {
            $this->artisan('fixed-assets:migrate-private-storage')->assertExitCode(1);
        } finally {
            Storage::set('local', $realLocal);
        }

        Storage::disk('public')->assertMissing($file1);
        Storage::disk('local')->assertExists($file1);
        Storage::disk('public')->assertExists($file2);

        // Retry completes remaining file cleanly
        $this->artisan('fixed-assets:migrate-private-storage')->assertSuccessful();
        Storage::disk('public')->assertMissing($file2);
        Storage::disk('local')->assertExists($file2);
        $this->assertSame([], Storage::disk('public')->allFiles('fixed-assets'));

        // 6. R4: Partial-write corruption AFTER successful public source deletion:
        // Simulate latest.json AND manifest JSON being truncated/corrupted after source deletion,
        // plus missing local copy -> rollback MUST reconstruct from immutable verified journal and restore!
        $corruptBatchFile = 'fixed-assets/assets/post-delete-corrupt.png';
        Storage::disk('public')->put($corruptBatchFile, 'post-delete-journal-bytes');
        $this->artisan('fixed-assets:migrate-private-storage')->assertSuccessful();
        Storage::disk('public')->assertMissing($corruptBatchFile);

        $latestBeforeCorrupt = json_decode((string) Storage::disk('local')->get('fixed-assets-migration/manifests/latest.json'), true);
        $targetManifest = $latestBeforeCorrupt['manifest_path'];

        // Corrupt both latest.json and the batch manifest JSON AND remove the local migrated copy
        Storage::disk('local')->put('fixed-assets-migration/manifests/latest.json', '{"broken":');
        Storage::disk('local')->put($targetManifest, '{"entries": [CORRUPT');
        Storage::disk('local')->delete($corruptBatchFile);
        Storage::disk('local')->assertMissing($corruptBatchFile);

        // Rollback ignores corrupted latest.json & manifest, recovers from immutable verified journal & backup
        $this->artisan('fixed-assets:migrate-private-storage --rollback')->assertSuccessful();
        Storage::disk('local')->assertExists($corruptBatchFile);
        $this->assertSame('post-delete-journal-bytes', Storage::disk('local')->get($corruptBatchFile));
        $this->assertSame([], Storage::disk('public')->allFiles('fixed-assets'));

        // 7. R4: Partial temp write during atomic replacement preserves the prior valid manifest & latest.json
        $priorManifest = (string) Storage::disk('local')->get($targetManifest);
        $partialTempFail = new class($realLocal)
        {
            public function __construct(private readonly mixed $inner) {}

            public function put($path, $contents, $options = []): bool
            {
                if (str_contains((string) $path, '.tmp.') && str_contains((string) $path, 'fixed-assets-migration/manifests/')) {
                    // Simulate partial/corrupt temp write that fails verification or fails mid-write
                    $this->inner->put($path, '{"truncated":');

                    return false;
                }

                return $this->inner->put($path, $contents, $options);
            }

            public function __call(string $name, array $arguments): mixed
            {
                return $this->inner->{$name}(...$arguments);
            }
        };
        $blockedFile = 'fixed-assets/assets/atomic-protect.png';
        Storage::disk('public')->put($blockedFile, 'atomic-bytes');
        Storage::set('local', $partialTempFail);
        try {
            $this->artisan('fixed-assets:migrate-private-storage')->assertExitCode(1);
        } finally {
            Storage::set('local', $realLocal);
        }
        $this->assertSame($priorManifest, (string) Storage::disk('local')->get($targetManifest));
        Storage::disk('public')->assertExists($blockedFile);
        $this->artisan('fixed-assets:migrate-private-storage')->assertSuccessful();

        // 8. R4: Skipped/unsafe managed public file NEVER returns SUCCESS while residual public files remain
        $unsafeSkipped = 'fixed-assets/..unsafe/residual.txt';
        Storage::disk('public')->put($unsafeSkipped, 'unsafe-residual');
        $this->artisan('fixed-assets:migrate-private-storage')->assertExitCode(1);
        Storage::disk('public')->delete($unsafeSkipped);
        $this->artisan('fixed-assets:migrate-private-storage')->assertSuccessful();
    }

    public function test_stage6b_multi_batch_recovery_backup_sha256_corrupted_records_and_residual_detection(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        // 0. Empty state: rollback with zero manifests or journals aborts nonzero
        $this->artisan('fixed-assets:migrate-private-storage --rollback')
            ->expectsOutputToContain('ROLLBACK_ABORTED')
            ->assertExitCode(1);

        $realLocal = Storage::disk('local');
        $realPublic = Storage::disk('public');

        // Seed previously private & unrelated private files that MUST always be preserved
        $prevPrivate = 'fixed-assets/handover-evidence/prev-private.jpg';
        $unrelatedPrivate = 'expenses/private/exp-999.pdf';
        Storage::disk('local')->put($prevPrivate, 'prev-private-v1');
        Storage::disk('local')->put($unrelatedPrivate, 'unrelated-private-v1');

        // 1. Batch 1 (interrupted): file1 moves cleanly, file2 fails public deletion -> exits 1
        $file1 = 'fixed-assets/assets/batch1-asset.png';
        $file2 = 'fixed-assets/modification_doc/batch1-retry.jpg';
        Storage::disk('public')->put($file1, 'batch1-asset-bytes');
        Storage::disk('public')->put($file2, 'batch1-retry-bytes');

        $failSecondDelete = new class($realPublic, $file2)
        {
            public function __construct(
                private readonly mixed $inner,
                private readonly string $failPath,
            ) {}

            public function delete($paths): bool
            {
                if ($paths === $this->failPath) {
                    return false;
                }

                return $this->inner->delete($paths);
            }

            public function __call(string $name, array $arguments): mixed
            {
                return $this->inner->{$name}(...$arguments);
            }
        };

        Storage::set('public', $failSecondDelete);
        try {
            $this->artisan('fixed-assets:migrate-private-storage')->assertExitCode(1);
        } finally {
            Storage::set('public', $realPublic);
        }

        Storage::disk('public')->assertMissing($file1);
        Storage::disk('local')->assertExists($file1);
        Storage::disk('public')->assertExists($file2);
        Storage::disk('local')->assertExists($file2);

        $batch1Latest = json_decode((string) Storage::disk('local')->get('fixed-assets-migration/manifests/latest.json'), true);
        $batch1Id = $batch1Latest['batch_id'];

        // 2. Batch 2 (retry + new file + brand-owner/asset-overview file): completes and updates latest.json
        $file3 = 'brand-owner/asset-overview/01a22e35-72ad-7043-b9fb-4cfea1a1acf6/asset_overview_20261201_report.csv';
        Storage::disk('public')->put($file3, "Branch,A\n");

        // Ensure distinct second/timestamp ordering when two batches run rapidly
        Carbon::setTestNow(now()->addSeconds(2));
        try {
            $this->artisan('fixed-assets:migrate-private-storage')->assertSuccessful();
        } finally {
            Carbon::setTestNow();
        }

        $batch2Latest = json_decode((string) Storage::disk('local')->get('fixed-assets-migration/manifests/latest.json'), true);
        $batch2Id = $batch2Latest['batch_id'];
        $this->assertNotSame($batch1Id, $batch2Id);

        // Add a newer private file created AFTER migration
        $newerPrivate = 'fixed-assets/invoices/newer-post-migration.pdf';
        Storage::disk('local')->put($newerPrivate, 'newer-invoice-bytes');

        // 3. Multi-batch recovery: lose file1 (Batch 1 only) AND file3 (Batch 2), run --rollback WITHOUT --manifest.
        // Every migration batch MUST be accounted for and restored, while newer & unrelated private files stay intact.
        Storage::disk('local')->delete([$file1, $file3]);
        Storage::disk('local')->assertMissing($file1);
        Storage::disk('local')->assertMissing($file3);

        $this->artisan('fixed-assets:migrate-private-storage --rollback')
            ->expectsOutputToContain('batches=2')
            ->assertSuccessful();

        $this->assertSame('batch1-asset-bytes', Storage::disk('local')->get($file1));
        $this->assertSame('batch1-retry-bytes', Storage::disk('local')->get($file2));
        $this->assertSame("Branch,A\n", Storage::disk('local')->get($file3));
        $this->assertSame('prev-private-v1', Storage::disk('local')->get($prevPrivate));
        $this->assertSame('unrelated-private-v1', Storage::disk('local')->get($unrelatedPrivate));
        $this->assertSame('newer-invoice-bytes', Storage::disk('local')->get($newerPrivate));
        $this->assertSame([], Storage::disk('public')->allFiles('fixed-assets'));
        $this->assertSame([], Storage::disk('public')->allFiles('brand-owner/asset-overview'));

        // 4. Explicit batch recovery (--manifest=<batch1Id>) with corrupted manifest JSON -> falls back to Batch 1 journal
        $batch1ManifestPath = "fixed-assets-migration/manifests/{$batch1Id}.json";
        Storage::disk('local')->put($batch1ManifestPath, '{CORRUPT_BATCH1_MANIFEST');
        Storage::disk('local')->delete($file1);
        Storage::disk('local')->assertMissing($file1);

        $this->artisan("fixed-assets:migrate-private-storage --rollback --manifest={$batch1Id}")
            ->expectsOutputToContain('batches=1')
            ->assertSuccessful();
        $this->assertSame('batch1-asset-bytes', Storage::disk('local')->get($file1));
        $this->assertSame('newer-invoice-bytes', Storage::disk('local')->get($newerPrivate));

        // 5. Residual public file detection under brand-owner/asset-overview fails both --rollback --dry-run and forward run
        $unsafeOverviewResidual = 'brand-owner/asset-overview/..unsafe/residual.csv';
        Storage::disk('public')->put($unsafeOverviewResidual, 'unsafe-overview');
        $this->artisan('fixed-assets:migrate-private-storage --rollback --dry-run')->assertExitCode(1);
        $this->artisan('fixed-assets:migrate-private-storage')->assertExitCode(1);
        Storage::disk('public')->delete($unsafeOverviewResidual);

        // 6. Backup SHA-256 verification failure: corrupt Batch 2 backup & delete file3 -> must fail nonzero without writing corrupt bytes
        $batch2BackupFile3 = "fixed-assets-migration/backups/{$batch2Id}/{$file3}";
        $originalBackupBytes = (string) Storage::disk('local')->get($batch2BackupFile3);
        Storage::disk('local')->put($batch2BackupFile3, 'TAMPERED_BACKUP_BYTES');
        Storage::disk('local')->delete($file3);

        $this->artisan("fixed-assets:migrate-private-storage --rollback --manifest={$batch2Id} --dry-run")
            ->expectsOutputToContain('Backup SHA-256 mismatch')
            ->assertExitCode(1);
        $this->artisan("fixed-assets:migrate-private-storage --rollback --manifest={$batch2Id}")
            ->expectsOutputToContain('Backup SHA-256 mismatch')
            ->assertExitCode(1);
        Storage::disk('local')->assertMissing($file3);

        // Restore genuine backup and confirm recovery succeeds cleanly
        Storage::disk('local')->put($batch2BackupFile3, $originalBackupBytes);
        $this->artisan("fixed-assets:migrate-private-storage --rollback --manifest={$batch2Id}")->assertSuccessful();
        $this->assertSame("Branch,A\n", Storage::disk('local')->get($file3));

        // 7. Corrupted recovery records: corrupt one journal entry (entry_sha256 mismatch) while manifest is also corrupt -> MUST fail nonzero
        $journalDir = "fixed-assets-migration/journals/{$batch1Id}";
        $journalFiles = Storage::disk('local')->files($journalDir);
        sort($journalFiles);
        $targetJournal = collect($journalFiles)->first(fn (string $f) => str_contains($f, '-moved.json'));
        $this->assertNotNull($targetJournal);

        $originalJournal = (string) Storage::disk('local')->get((string) $targetJournal);
        $decodedJournal = json_decode($originalJournal, true);
        $decodedJournal['payload']['sha256'] = str_repeat('0', 64); // breaks entry_sha256 verification
        Storage::disk('local')->put($batch1ManifestPath, '{CORRUPT_AGAIN');
        Storage::disk('local')->put((string) $targetJournal, json_encode($decodedJournal));

        $this->artisan("fixed-assets:migrate-private-storage --rollback --manifest={$batch1Id}")
            ->expectsOutputToContain('entry_sha256 mismatch')
            ->assertExitCode(1);

        // Also fails in all-batch rollback (does not silently ignore Batch 1 corruption)
        $this->artisan('fixed-assets:migrate-private-storage --rollback')
            ->expectsOutputToContain('entry_sha256 mismatch')
            ->assertExitCode(1);

        // Restore journal & verify clean all-batch dry-run & rollback succeed
        Storage::disk('local')->put((string) $targetJournal, $originalJournal);
        $this->artisan('fixed-assets:migrate-private-storage --rollback --dry-run')->assertSuccessful();
        $this->artisan('fixed-assets:migrate-private-storage --rollback')->assertSuccessful();
        $this->assertSame('newer-invoice-bytes', Storage::disk('local')->get($newerPrivate));
        $this->assertSame('unrelated-private-v1', Storage::disk('local')->get($unrelatedPrivate));
    }

    public function test_stage6c1_rollback_preserves_newer_content_and_enforces_journal_integrity_even_with_valid_manifest(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $assetPath = 'fixed-assets/assets/newer-collision.png';
        $sensitivePath = 'fixed-assets/invoices/sensitive-inv.pdf';
        Storage::disk('public')->put($assetPath, 'v1-migrated-bytes');
        Storage::disk('public')->put($sensitivePath, 'sensitive-v1-bytes');

        $this->artisan('fixed-assets:migrate-private-storage')->assertSuccessful();
        $this->assertSame([], Storage::disk('public')->allFiles('fixed-assets'));

        $latest = json_decode((string) Storage::disk('local')->get('fixed-assets-migration/manifests/latest.json'), true);
        $batchId = $latest['batch_id'];
        $manifestPath = $latest['manifest_path'];
        $validManifestRaw = (string) Storage::disk('local')->get($manifestPath);

        // 1. Overwrite destination path with newer/different private content -> rollback MUST NOT overwrite it
        Storage::disk('local')->put($assetPath, 'newer-v2-private-bytes');

        $this->artisan('fixed-assets:migrate-private-storage --rollback --dry-run')
            ->expectsOutputToContain('ROLLBACK_CONFLICT')
            ->assertExitCode(1);
        $this->artisan('fixed-assets:migrate-private-storage --rollback')
            ->expectsOutputToContain('ROLLBACK_CONFLICT')
            ->assertExitCode(1);

        $this->assertSame('newer-v2-private-bytes', Storage::disk('local')->get($assetPath));
        $this->assertSame('sensitive-v1-bytes', Storage::disk('local')->get($sensitivePath));
        $this->assertSame([], Storage::disk('public')->allFiles('fixed-assets'));
        $this->assertSame([], Storage::disk('public')->allFiles('brand-owner/asset-overview'));

        // Restore v1 bytes at assetPath so destination matches cleanly before journal-integrity tests
        Storage::disk('local')->put($assetPath, 'v1-migrated-bytes');

        // 2. Valid manifest MUST NOT bypass corrupted journal integrity checks
        $journalDir = "fixed-assets-migration/journals/{$batchId}";
        $journalFiles = Storage::disk('local')->files($journalDir);
        sort($journalFiles);
        $movedJournal = collect($journalFiles)->first(fn (string $f) => str_contains($f, '-moved.json'));
        $this->assertNotNull($movedJournal);
        $originalJournal = (string) Storage::disk('local')->get((string) $movedJournal);

        // Tamper journal entry while keeping manifest JSON 100% valid
        $tampered = json_decode($originalJournal, true);
        $tampered['payload']['sha256'] = str_repeat('f', 64);
        Storage::disk('local')->put((string) $movedJournal, json_encode($tampered));
        $this->assertSame($validManifestRaw, (string) Storage::disk('local')->get($manifestPath));

        $this->artisan("fixed-assets:migrate-private-storage --rollback --manifest={$batchId} --dry-run")
            ->expectsOutputToContain('entry_sha256 mismatch')
            ->assertExitCode(1);
        $this->artisan('fixed-assets:migrate-private-storage --rollback')
            ->expectsOutputToContain('entry_sha256 mismatch')
            ->assertExitCode(1);
        $this->assertSame([], Storage::disk('public')->allFiles('fixed-assets'));

        // 3. Intact journal + tampered valid-JSON manifest MUST fail safely on manifest/journal mismatch
        Storage::disk('local')->put((string) $movedJournal, $originalJournal);
        $tamperedManifest = json_decode($validManifestRaw, true);
        $tamperedManifest['entries'][0]['sha256'] = str_repeat('a', 64);
        Storage::disk('local')->put($manifestPath, json_encode($tamperedManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $this->artisan('fixed-assets:migrate-private-storage --rollback --dry-run')
            ->expectsOutputToContain('Manifest/journal sha256 mismatch')
            ->assertExitCode(1);
        $this->artisan('fixed-assets:migrate-private-storage --rollback')
            ->expectsOutputToContain('Manifest/journal sha256 mismatch')
            ->assertExitCode(1);
        $this->assertSame([], Storage::disk('public')->allFiles('fixed-assets'));

        // Restore valid manifest and confirm clean recovery passes
        Storage::disk('local')->put($manifestPath, $validManifestRaw);
        $this->artisan('fixed-assets:migrate-private-storage --rollback --dry-run')->assertSuccessful();
        $this->artisan('fixed-assets:migrate-private-storage --rollback')->assertSuccessful();
        $this->assertSame([], Storage::disk('public')->allFiles('fixed-assets'));
        $this->assertSame([], Storage::disk('public')->allFiles('brand-owner/asset-overview'));
    }

    public function test_stage6c1_r2_aborts_before_any_mutation_when_destination_missing_and_recovery_metadata_untrusted(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $assetPath = 'fixed-assets/assets/r2-intact.png';
        $missingPath = 'fixed-assets/invoices/r2-missing.pdf';
        $unrelatedPrivate = 'expenses/private/r2-untouched.pdf';

        Storage::disk('public')->put($assetPath, 'r2-intact-bytes');
        Storage::disk('public')->put($missingPath, 'r2-missing-bytes');
        Storage::disk('local')->put($unrelatedPrivate, 'r2-unrelated-bytes');

        $this->artisan('fixed-assets:migrate-private-storage')->assertSuccessful();
        $this->assertSame([], Storage::disk('public')->allFiles('fixed-assets'));

        $latest = json_decode((string) Storage::disk('local')->get('fixed-assets-migration/manifests/latest.json'), true);
        $batchId = $latest['batch_id'];
        $manifestPath = $latest['manifest_path'];
        $validManifestRaw = (string) Storage::disk('local')->get($manifestPath);
        $journalDir = "fixed-assets-migration/journals/{$batchId}";

        // Delete one migrated destination file so rollback would want to restore it if allowed
        Storage::disk('local')->delete($missingPath);
        Storage::disk('local')->assertMissing($missingPath);

        $journalFiles = Storage::disk('local')->files($journalDir);
        sort($journalFiles);
        $movedJournal = collect($journalFiles)->first(fn (string $f) => str_contains($f, '-moved.json'));
        $this->assertNotNull($movedJournal);
        $originalJournal = (string) Storage::disk('local')->get((string) $movedJournal);

        // Case A: Valid manifest + corrupted journal + missing destination -> MUST abort BEFORE restoring or writing rollback record
        $corruptedJournal = json_decode($originalJournal, true);
        $corruptedJournal['payload']['sha256'] = str_repeat('e', 64);
        Storage::disk('local')->put((string) $movedJournal, json_encode($corruptedJournal));

        $this->artisan('fixed-assets:migrate-private-storage --rollback')
            ->expectsOutputToContain('ROLLBACK_ABORTED')
            ->assertExitCode(1);

        Storage::disk('local')->assertMissing($missingPath);
        $this->assertSame('r2-intact-bytes', Storage::disk('local')->get($assetPath));
        $this->assertSame('r2-unrelated-bytes', Storage::disk('local')->get($unrelatedPrivate));
        $this->assertSame($validManifestRaw, (string) Storage::disk('local')->get($manifestPath));
        $this->assertCount(0, collect(Storage::disk('local')->files($journalDir))->filter(fn (string $f) => str_contains($f, 'rolled_back')));
        $this->assertSame([], Storage::disk('public')->allFiles('fixed-assets'));

        // Case B: Intact journal + inconsistent valid manifest (forged backup_path & sha256) + missing destination -> MUST abort BEFORE any mutation
        Storage::disk('local')->put((string) $movedJournal, $originalJournal);
        $inconsistentManifest = json_decode($validManifestRaw, true);
        foreach ($inconsistentManifest['entries'] as &$entry) {
            if (($entry['path'] ?? '') === $missingPath) {
                $entry['backup_path'] = "fixed-assets-migration/backups/{$batchId}/{$assetPath}";
                $entry['sha256'] = hash('sha256', 'r2-intact-bytes');
            }
        }
        unset($entry);
        $inconsistentManifestRaw = (string) json_encode($inconsistentManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        Storage::disk('local')->put($manifestPath, $inconsistentManifestRaw);

        $this->artisan('fixed-assets:migrate-private-storage --rollback')
            ->expectsOutputToContain('ROLLBACK_ABORTED')
            ->assertExitCode(1);

        Storage::disk('local')->assertMissing($missingPath);
        $this->assertSame('r2-intact-bytes', Storage::disk('local')->get($assetPath));
        $this->assertSame('r2-unrelated-bytes', Storage::disk('local')->get($unrelatedPrivate));
        $this->assertSame($inconsistentManifestRaw, (string) Storage::disk('local')->get($manifestPath));
        $this->assertCount(0, collect(Storage::disk('local')->files($journalDir))->filter(fn (string $f) => str_contains($f, 'rolled_back')));
        $this->assertSame([], Storage::disk('public')->allFiles('fixed-assets'));

        // Case C: Cross-entry conflict on assetPath while missingPath is missing -> aborts BEFORE restoring missingPath or overwriting newer assetPath
        Storage::disk('local')->put($manifestPath, $validManifestRaw);
        Storage::disk('local')->put($assetPath, 'newer-r2-content');

        $this->artisan('fixed-assets:migrate-private-storage --rollback')
            ->expectsOutputToContain('ROLLBACK_CONFLICT')
            ->assertExitCode(1);

        Storage::disk('local')->assertMissing($missingPath);
        $this->assertSame('newer-r2-content', Storage::disk('local')->get($assetPath));
        $this->assertSame('r2-unrelated-bytes', Storage::disk('local')->get($unrelatedPrivate));
        $this->assertCount(0, collect(Storage::disk('local')->files($journalDir))->filter(fn (string $f) => str_contains($f, 'rolled_back')));

        // Case D: Valid recovery still succeeds cleanly once destination conflict is resolved
        Storage::disk('local')->put($assetPath, 'r2-intact-bytes');
        $this->artisan('fixed-assets:migrate-private-storage --rollback')
            ->expectsOutputToContain('Safe private rollback complete')
            ->assertSuccessful();

        $this->assertSame('r2-missing-bytes', Storage::disk('local')->get($missingPath));
        $this->assertSame('r2-intact-bytes', Storage::disk('local')->get($assetPath));
        $this->assertSame('r2-unrelated-bytes', Storage::disk('local')->get($unrelatedPrivate));
        $this->assertCount(1, collect(Storage::disk('local')->files($journalDir))->filter(fn (string $f) => str_contains($f, 'rolled_back')));
        $finalManifest = json_decode((string) Storage::disk('local')->get($manifestPath), true);
        $this->assertSame(0, $finalManifest['rollback_errors'] ?? null);
        $this->assertSame([], Storage::disk('public')->allFiles('fixed-assets'));
        $this->assertSame([], Storage::disk('public')->allFiles('brand-owner/asset-overview'));
    }
}
