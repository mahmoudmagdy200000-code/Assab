<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Modules\Admin\Models\AsabBrand;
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
use Modules\FixedAssets\Models\Attachment;
use Modules\FixedAssets\Models\FixedAsset;
use Modules\FixedAssets\Models\Handover;
use Modules\FixedAssets\Models\HandoverItem;
use Modules\FixedAssets\Models\ModificationRequest;
use Modules\FixedAssets\Services\FixedAssetMediaService;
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

        return compact(
            'company', 'brand', 'branchA', 'branchB',
            'managerA', 'managerB', 'accountantA', 'accountantB',
            'owner', 'otherCompany', 'otherBrand', 'otherBranch', 'otherOwner'
        );
    }

    public function test_new_branch_uploads_and_modifications_store_privately_and_enforce_isolation(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $f = $this->createTenantFixture();

        // 1. Branch Manager registers asset with photo + invoice -> stored on 'local', never 'public'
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

        // Authorized manager & owner can read; anonymous, cross-branch manager, and foreign owner cannot
        $this->get("/api/v1/branch-manager/fixed-assets/requests/modifications/{$modId}/evidence")->assertOk();

        $this->actingAs($f['managerB'], 'sanctum');
        $this->get("/api/v1/branch-manager/fixed-assets/requests/modifications/{$modId}/evidence")->assertNotFound();

        $this->actingAs($f['owner'], 'sanctum');
        $this->get("/api/brand-owner/fixed-assets/requests/modification/{$modId}/evidence")->assertOk();

        $this->actingAs($f['otherOwner'], 'sanctum');
        $this->get("/api/brand-owner/fixed-assets/requests/modification/{$modId}/evidence")->assertNotFound();

        auth()->forgetGuards();
        $this->getJson("/api/v1/branch-manager/fixed-assets/requests/modifications/{$modId}/evidence")->assertUnauthorized();
        $this->getJson("/api/brand-owner/fixed-assets/requests/modification/{$modId}/evidence")->assertUnauthorized();
    }

    public function test_signed_media_blocks_unsigned_tampered_and_restricted_evidence_paths(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $imagePath = 'fixed-assets/assets/sample-asset.png';
        $restrictedPath = 'fixed-assets/modification_doc/secret.jpg';
        Storage::disk('local')->put($imagePath, 'png-bytes');
        Storage::disk('local')->put($restrictedPath, 'secret-bytes');

        $signedUrl = FixedAssetMediaService::signedUrl($imagePath);
        $this->assertStringContainsString('/api/v1/fixed-assets/media/', $signedUrl);
        $this->assertStringNotContainsString('/storage/', $signedUrl);

        // Valid signed URL works
        $this->get($signedUrl)->assertOk();

        // Tampered signature fails with 403
        $this->get($signedUrl.'tamper')->assertForbidden();

        // Unsigned request fails with 403
        $token = rtrim(strtr(base64_encode($imagePath), '+/', '-_'), '=');
        $this->get("/api/v1/fixed-assets/media/{$token}")->assertForbidden();

        // Restricted evidence path returns empty from signedUrl() and 403 even if signed
        $this->assertSame('', FixedAssetMediaService::signedUrl($restrictedPath));
        $restrictedToken = rtrim(strtr(base64_encode($restrictedPath), '+/', '-_'), '=');
        $routeName = \Illuminate\Support\Facades\Route::has('apilocale.fixed-assets.media')
            ? 'apilocale.fixed-assets.media'
            : 'api.fixed-assets.media';
        $forgedSigned = URL::temporarySignedRoute($routeName, now()->addMinutes(10), ['token' => $restrictedToken]);
        $this->get($forgedSigned)->assertForbidden();

        // Non-fixed-assets path (e.g. manager avatar) stays on /storage/
        $this->assertStringContainsString('/storage/managers/avatar.jpg', FixedAssetMediaService::signedUrl('managers/avatar.jpg'));
    }

    public function test_historical_storage_migration_is_idempotent_non_destructive_and_preserves_other_modules(): void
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

        // Historical public handover evidence & legacy modification doc + unrelated expense file
        $legacyHandoverPath = 'fixed-assets/handover/legacy-ev.jpg';
        $legacyModPath = 'fixed-assets/modification_doc/legacy-mod.jpg';
        $unrelatedExpensePath = 'expenses/2026/receipt-99.pdf';

        Storage::disk('public')->put($legacyHandoverPath, 'handover-bytes-v1');
        Storage::disk('public')->put($legacyModPath, 'mod-bytes-v1');
        Storage::disk('public')->put($unrelatedExpensePath, 'expense-bytes-v1');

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
        Storage::disk('public')->assertExists($legacyModPath);
        Storage::disk('local')->assertMissing($legacyHandoverPath);

        // Forward migration moves Fixed Assets files to local, removes public copy, leaves expenses untouched
        $this->artisan('fixed-assets:migrate-private-storage')->assertSuccessful();
        Storage::disk('local')->assertExists($legacyHandoverPath);
        Storage::disk('local')->assertExists($legacyModPath);
        Storage::disk('public')->assertMissing($legacyHandoverPath);
        Storage::disk('public')->assertMissing($legacyModPath);
        Storage::disk('public')->assertExists($unrelatedExpensePath);
        $this->assertSame('handover-bytes-v1', Storage::disk('local')->get($legacyHandoverPath));
        $this->assertSame('mod-bytes-v1', Storage::disk('local')->get($legacyModPath));

        // Idempotent re-run succeeds with no errors
        $this->artisan('fixed-assets:migrate-private-storage')->assertSuccessful();

        // Authorized access STILL works AFTER migration
        $this->get("/api/v1/branch-manager/fixed-assets/handover/sessions/{$handover->id}/items/{$handoverItem->id}/evidence")->assertOk();
        $this->get("/api/v1/branch-manager/fixed-assets/requests/modifications/{$mod->id}/evidence")->assertOk();

        // Cross-branch manager still blocked
        $this->actingAs($f['managerB'], 'sanctum');
        $this->get("/api/v1/branch-manager/fixed-assets/handover/sessions/{$handover->id}/items/{$handoverItem->id}/evidence")->assertNotFound();
        $this->get("/api/v1/branch-manager/fixed-assets/requests/modifications/{$mod->id}/evidence")->assertNotFound();

        // Rollback restores files cleanly to public disk
        $this->artisan('fixed-assets:migrate-private-storage --rollback')->assertSuccessful();
        Storage::disk('public')->assertExists($legacyHandoverPath);
        Storage::disk('public')->assertExists($legacyModPath);
        Storage::disk('local')->assertMissing($legacyHandoverPath);
        Storage::disk('local')->assertMissing($legacyModPath);
    }
}
