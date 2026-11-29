<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabIdentityMap;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\Asset;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Employee;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\Cashier\Models\Cashier;
use Modules\BrandOwner\Models\BrandOwner;
use Modules\BrandOwner\Services\BrandOwnerFixedAssetsTransferService;
use Modules\BrandOwner\Services\BrandOwnerFixedAssetsModificationService;
use Modules\FixedAssets\Models\AssetType;
use Modules\FixedAssets\Models\AssetZone;
use Modules\FixedAssets\Models\FixedAsset;
use Modules\FixedAssets\Models\ModificationRequest;
use Modules\FixedAssets\Models\Handover;
use Modules\FixedAssets\Models\TransferDisposalItem;
use Modules\FixedAssets\Services\ReceiveAssetsService;
use Modules\FixedAssets\Services\TransferDisposalService;
use Modules\FixedAssets\Services\HandoverService;
use Tests\TestCase;
use Tests\Concerns\LinksMobileBrandScope;

class FixedAssetsStage2TransferTest extends TestCase
{
    use RefreshDatabase;
    use LinksMobileBrandScope;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    public function test_custody_history_migration_can_be_rolled_back_and_reapplied_on_isolated_sqlite(): void
    {
        $migration = require base_path('Modules/Admin/database/migrations/2026_11_29_000002_add_fixed_asset_custody_history.php');

        $migration->down();
        $this->assertFalse(Schema::hasTable('asab_asset_custody_transfers'));
        $this->assertFalse(Schema::hasColumn('asab_assets', 'custodian_employee_id'));

        $migration->up();
        $this->assertTrue(Schema::hasTable('asab_asset_custody_transfers'));
        $this->assertTrue(Schema::hasColumn('asab_assets', 'custodian_employee_id'));
    }

    public function test_transfer_receipt_evidence_migration_is_reversible_on_isolated_sqlite(): void
    {
        $migration = require base_path('Modules/FixedAssets/database/migrations/2026_11_30_000001_add_fixed_asset_transfer_receipt_evidence.php');

        $migration->down();
        $this->assertFalse(Schema::hasColumn('fixed_asset_transfer_disposal_items', 'received_at'));
        $migration->up();
        $this->assertTrue(Schema::hasColumn('fixed_asset_transfer_disposal_items', 'received_at'));
        $this->assertTrue(Schema::hasColumn('fixed_asset_transfer_disposal_items', 'received_by_id'));
        $this->assertTrue(Schema::hasColumn('fixed_asset_transfer_disposal_items', 'received_branch_id'));
    }

    public function test_transfer_receipt_migration_upgrades_and_rolls_back_a_populated_legacy_table(): void
    {
        $migration = require base_path('Modules/FixedAssets/database/migrations/2026_11_30_000001_add_fixed_asset_transfer_receipt_evidence.php');
        $branch = Branch::factory()->create();
        $manager = BranchManager::factory()->create(['branch_id' => $branch->id]);
        $asset = FixedAsset::create([
            'name' => 'Populated migration asset', 'code' => 'FA-MIG-R2', 'branch_id' => $branch->id,
            'status' => 'excellent', 'value' => '1.00',
        ]);
        $request = \Modules\FixedAssets\Models\TransferDisposalRequest::create([
            'kind' => 'transfer_to_branch', 'branch_id' => $branch->id, 'requested_by_id' => $manager->id,
            'status' => 'approved', 'auto_approve' => false,
        ]);

        $migration->down();
        $item = TransferDisposalItem::create([
            'request_id' => $request->id, 'asset_id' => $asset->id, 'status' => 'approved',
            'transfer_reason' => 'Historical approved record',
        ]);
        $this->assertSame('Historical approved record', DB::table('fixed_asset_transfer_disposal_items')->where('id', $item->id)->value('transfer_reason'));

        $migration->up();
        $this->assertSame(1, DB::table('fixed_asset_transfer_disposal_items')->where('id', $item->id)->count());
        $this->assertNull(DB::table('fixed_asset_transfer_disposal_items')->where('id', $item->id)->value('received_at'));

        DB::table('fixed_asset_transfer_disposal_items')->where('id', $item->id)->update([
            'received_at' => now(), 'received_by_id' => $manager->id, 'received_branch_id' => $branch->id,
        ]);
        $migration->down();
        $this->assertSame(1, DB::table('fixed_asset_transfer_disposal_items')->where('id', $item->id)->count());
        $migration->up();
        $this->assertSame('Historical approved record', DB::table('fixed_asset_transfer_disposal_items')->where('id', $item->id)->value('transfer_reason'));
        $this->assertNull(DB::table('fixed_asset_transfer_disposal_items')->where('id', $item->id)->value('received_at'));
    }

    public function test_approved_mobile_receipt_atomically_mirrors_dashboard_asset_and_history(): void
    {
        $company = AsabCompany::create(['name' => 'FA Stage 2', 'plan' => 'Basic', 'status' => 'active']);
        $brandId = (string) \Illuminate\Support\Str::uuid();
        AsabBrand::create(['id' => $brandId, 'company_id' => $company->id, 'name' => 'Stage 2 brand', 'status' => 'active']);
        $source = Branch::factory()->create(['asab_company_id' => $company->id, 'asab_brand_id' => $brandId, 'name' => 'Source']);
        $destination = Branch::factory()->create(['asab_company_id' => $company->id, 'asab_brand_id' => $brandId, 'name' => 'Destination']);
        $sourceManager = BranchManager::factory()->create(['branch_id' => $source->id]);
        $destinationManager = BranchManager::factory()->create(['branch_id' => $destination->id]);
        $sourceCustodian = Employee::create([
            'company_id' => $company->id, 'branch_id' => $source->id,
            'emp_number' => 'SRC-01', 'name' => 'Source custodian', 'role' => 'staff', 'status' => 'active',
        ]);
        $asabAsset = Asset::create([
            'company_id' => $company->id, 'public_id' => 'FA-MOVE-01', 'name' => 'Linked transfer asset',
            'category' => 'equipment', 'branch_id' => $source->id, 'cost' => 12345,
            'original_value_documented' => true, 'status' => 'active', 'custodian' => $sourceCustodian->name,
            'custodian_employee_id' => $sourceCustodian->id,
        ]);
        $zoneSource = AssetZone::create(['name' => 'Source zone', 'branch_id' => $source->id, 'is_active' => true]);
        $zoneDestination = AssetZone::create(['name' => 'Destination zone', 'branch_id' => $destination->id, 'is_active' => true]);
        $assetType = AssetType::create(['name' => 'Equipment', 'is_active' => true]);
        $mobileAsset = FixedAsset::create([
            'asab_asset_id' => $asabAsset->id,
            'name' => $asabAsset->name,
            'code' => 'FA-STAGE2-MOVE',
            'branch_id' => $source->id,
            'zone_id' => $zoneSource->id,
            'asset_type_id' => $assetType->id,
            'status' => 'excellent',
            'value' => '123.45',
        ]);

        $request = app(TransferDisposalService::class)->create([
            'type' => 'transfer_to_branch',
            'branchId' => $destination->id,
            'assets' => [['assetId' => $mobileAsset->id, 'transferReason' => 'Approved relocation']],
        ], $sourceManager);
        $item = $request->items()->firstOrFail();

        try {
            app(ReceiveAssetsService::class)->confirmSingle((string) $item->id, 'transfer', [
                'assignedZoneId' => $zoneDestination->id,
                'assetTypeId' => $assetType->id,
                'assetCount' => 1,
                'excellentCount' => 1,
                'needAttentionCount' => 0,
                'problemCount' => 0,
            ], $destinationManager);
            $this->fail('A pending transfer cannot be received before the approval lifecycle completes.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(409, $exception->getCode());
        }

        $this->assertSame($source->id, $mobileAsset->fresh()->branch_id);
        $this->assertSame($source->id, $asabAsset->fresh()->branch_id);
        app(TransferDisposalService::class)->approveTransfer($request->id, $source->id, $sourceManager);
        app(TransferDisposalService::class)->approveTransferItemDest($item->id, $destinationManager);
        $owner = BrandOwner::create([
            'name' => 'Brand owner', 'email' => 'fa-stage2-owner@example.test',
            'password' => 'secret-password', 'is_active' => true, 'status' => 'active',
        ]);
        $this->linkOwnerToExistingBrand($owner, $company, $brandId);
        app(BrandOwnerFixedAssetsTransferService::class)->approve($item->id, $owner);

        $receivePayload = [
            'assignedZoneId' => $zoneDestination->id,
            'assetTypeId' => $assetType->id,
            'assetCount' => 1,
            'excellentCount' => 1,
            'needAttentionCount' => 0,
            'problemCount' => 0,
        ];
        app(ReceiveAssetsService::class)->confirmSingle((string) $item->id, 'transfer', $receivePayload, $destinationManager);

        try {
            app(ReceiveAssetsService::class)->confirmSingle((string) $item->id, 'transfer', $receivePayload, $destinationManager);
            $this->fail('A completed receipt cannot be replayed.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(409, $exception->getCode());
        }

        $this->assertSame($destination->id, $mobileAsset->fresh()->branch_id);
        $this->assertSame($destination->id, $asabAsset->fresh()->branch_id);
        $this->assertNull($asabAsset->fresh()->custodian_employee_id);
        $this->assertSame(12345, $asabAsset->fresh()->cost);
        $this->assertSame($sourceCustodian->id, \Modules\Admin\Models\AssetCustodyTransfer::query()->sole()->from_employee_id);
        $this->assertSame($destinationManager->id, \Modules\Admin\Models\AssetCustodyTransfer::query()->sole()->actor_id);
        $this->assertSame(1, \Modules\Admin\Models\AssetCustodyTransfer::query()->sole()->source_transfer_item_id === $item->id ? 1 : 0);
        $this->assertSame(1, \Modules\FixedAssets\Models\ReceiveSession::query()->where('recipient_branch_id', $destination->id)->count());
        $this->assertSame('approved', $item->fresh()->status->value);

        $third = Branch::factory()->create(['asab_company_id' => $company->id, 'asab_brand_id' => $brandId, 'name' => 'Third']);
        $thirdManager = BranchManager::factory()->create(['branch_id' => $third->id]);
        $next = app(TransferDisposalService::class)->create([
            'type' => 'transfer_to_branch',
            'branchId' => $third->id,
            'assets' => [['assetId' => $mobileAsset->id, 'transferReason' => 'Second relocation']],
        ], $destinationManager);
        $this->assertCount(1, $next->items);
        $nextItem = $next->items->firstOrFail();
        app(TransferDisposalService::class)->approveTransfer($next->id, $destination->id, $destinationManager);
        app(TransferDisposalService::class)->approveTransferItemDest($nextItem->id, $thirdManager);
        app(BrandOwnerFixedAssetsTransferService::class)->approve($nextItem->id, $owner);
        $thirdZone = AssetZone::create(['name' => 'Third zone', 'branch_id' => $third->id, 'is_active' => true]);
        app(ReceiveAssetsService::class)->confirmSingle((string) $nextItem->id, 'transfer', [
            'assignedZoneId' => $thirdZone->id, 'assetTypeId' => $assetType->id,
            'assetCount' => 1, 'excellentCount' => 1, 'needAttentionCount' => 0, 'problemCount' => 0,
        ], $thirdManager);
        $this->assertSame($third->id, $mobileAsset->fresh()->branch_id);
        $this->assertNotNull($nextItem->fresh()->received_at);

        $history = app(\Modules\FixedAssets\Services\AssetHistoryService::class)->buildPayload($mobileAsset->fresh())['transfers'];
        $this->assertCount(2, $history['transfers'], 'History includes completed A→B and B→C movements only.');
        $movement = $history['transfers'][0];
        $this->assertSame((string) $sourceCustodian->id, $movement['fromEmployeeId']);
        $this->assertSame('Source custodian', $movement['fromEmployeeName']);
        $this->assertSame('Approved relocation', $movement['reason']);
        $this->assertSame((string) $destinationManager->id, $movement['actorId']);
        $this->assertNotEmpty($movement['timestamp']);
        $historyService = app(\Modules\FixedAssets\Services\AssetHistoryService::class);
        $this->assertNotNull($historyService->findForBranch((string) $mobileAsset->id, (string) $source->id));
        $this->assertNotNull($historyService->findForBranch((string) $mobileAsset->id, (string) $third->id));
        $this->actingAs($sourceManager, 'sanctum')
            ->getJson('/api/v1/branch-manager/fixed-assets/assets/'.$mobileAsset->id.'/history')
            ->assertOk()->assertJsonCount(2, 'data.data.transfers.transfers');
        $this->actingAs($thirdManager, 'sanctum')
            ->getJson('/api/v1/branch-manager/fixed-assets/assets/'.$mobileAsset->id.'/history')
            ->assertOk()->assertJsonCount(2, 'data.data.transfers.transfers');
        $unrelatedManager = BranchManager::factory()->create(['branch_id' => Branch::factory()->create()->id]);
        $this->actingAs($unrelatedManager, 'sanctum')
            ->getJson('/api/v1/branch-manager/fixed-assets/assets/'.$mobileAsset->id.'/history')
            ->assertNotFound();

        $legacyAsset = FixedAsset::create([
            'name' => 'Legacy chain asset', 'code' => 'FA-LEGACY-CHAIN-R2', 'branch_id' => $source->id,
            'status' => 'excellent', 'value' => '9.00',
        ]);
        $legacyRequest = app(TransferDisposalService::class)->create([
            'type' => 'transfer_to_branch', 'branchId' => $destination->id,
            'assets' => [['assetId' => $legacyAsset->id, 'transferReason' => 'Legacy linked movement']],
        ], $sourceManager);
        $legacyItem = $legacyRequest->items->firstOrFail();
        app(TransferDisposalService::class)->approveTransfer($legacyRequest->id, $source->id, $sourceManager);
        app(TransferDisposalService::class)->approveTransferItemDest($legacyItem->id, $destinationManager);
        app(BrandOwnerFixedAssetsTransferService::class)->approve($legacyItem->id, $owner);
        app(ReceiveAssetsService::class)->confirmSingle((string) $legacyItem->id, 'transfer', [
            'assignedZoneId' => $zoneDestination->id, 'assetTypeId' => $assetType->id,
            'assetCount' => 1, 'excellentCount' => 1, 'needAttentionCount' => 0, 'problemCount' => 0,
        ], $destinationManager);
        $this->assertSame($destination->id, $legacyAsset->fresh()->branch_id);
        $this->assertNotNull($legacyItem->fresh()->received_at);
    }

    public function test_legacy_approved_status_without_locked_approval_evidence_cannot_be_received(): void
    {
        $company = AsabCompany::create(['name' => 'FA Legacy', 'plan' => 'Basic', 'status' => 'active']);
        $brandId = (string) \Illuminate\Support\Str::uuid();
        $source = Branch::factory()->create(['asab_company_id' => $company->id, 'asab_brand_id' => $brandId]);
        $destination = Branch::factory()->create(['asab_company_id' => $company->id, 'asab_brand_id' => $brandId]);
        $sourceManager = BranchManager::factory()->create(['branch_id' => $source->id]);
        $destinationManager = BranchManager::factory()->create(['branch_id' => $destination->id]);
        $zone = AssetZone::create(['name' => 'Legacy destination', 'branch_id' => $destination->id, 'is_active' => true]);
        $type = AssetType::create(['name' => 'Legacy type', 'is_active' => true]);
        $asset = FixedAsset::create(['name' => 'Legacy asset', 'code' => 'FA-LEGACY-R2', 'branch_id' => $source->id, 'status' => 'excellent', 'value' => '1.00']);
        $request = \Modules\FixedAssets\Models\TransferDisposalRequest::create([
            'kind' => 'transfer_to_branch', 'branch_id' => $source->id, 'requested_by_id' => $sourceManager->id,
            'recipient_branch_id' => $destination->id, 'auto_approve' => true, 'status' => 'approved', 'approved_at' => now(),
        ]);
        $item = TransferDisposalItem::create(['request_id' => $request->id, 'asset_id' => $asset->id, 'status' => 'approved']);

        try {
            app(ReceiveAssetsService::class)->confirmSingle((string) $item->id, 'transfer', [
                'assignedZoneId' => $zone->id, 'assetTypeId' => $type->id,
                'assetCount' => 1, 'excellentCount' => 1, 'needAttentionCount' => 0, 'problemCount' => 0,
            ], $destinationManager);
            $this->fail('Legacy status and auto_approve alone are not durable approval evidence.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(409, $exception->getCode());
        }
        $this->assertSame($source->id, $asset->fresh()->branch_id);
        $this->assertSame(0, \Modules\FixedAssets\Models\ReceiveSession::count());
    }

    public function test_brand_owner_fixed_asset_transfer_and_modification_endpoints_are_scoped_by_identity_mapping(): void
    {
        $ownerA = BrandOwner::create(['name' => 'Owner A R2', 'email' => 'owner-a-r2@example.test', 'password' => 'secret-password', 'is_active' => true, 'status' => 'active']);
        $ownerB = BrandOwner::create(['name' => 'Owner B R2', 'email' => 'owner-b-r2@example.test', 'password' => 'secret-password', 'is_active' => true, 'status' => 'active']);
        $branchA = Branch::factory()->create();
        $branchB = Branch::factory()->create();
        $this->linkBrandOwner($ownerA, $branchA);
        $this->linkBrandOwner($ownerB, $branchB);
        $managerA = BranchManager::factory()->create(['branch_id' => $branchA->id]);
        $assetA = FixedAsset::create(['name' => 'Owner A asset', 'code' => 'FA-OWNER-A-R2', 'branch_id' => $branchA->id, 'status' => 'excellent', 'value' => '1.00']);
        $transferA = app(TransferDisposalService::class)->create([
            'type' => 'transfer_to_branch', 'branchId' => Branch::factory()->create(['asab_company_id' => $branchA->asab_company_id, 'asab_brand_id' => $branchA->asab_brand_id])->id,
            'assets' => [['assetId' => $assetA->id, 'transferReason' => 'Scoped transfer']],
        ], $managerA);
        $transferItemA = $transferA->items()->firstOrFail();
        $transferA->update(['status' => 'approved', 'approved_at' => now()]);
        $transferItemA->update(['status' => 'pending_final_approval', 'dest_decided_by_id' => $managerA->id, 'dest_decided_at' => now()]);

        $managerB = BranchManager::factory()->create(['branch_id' => $branchB->id]);
        $assetB = FixedAsset::create(['name' => 'Owner B asset', 'code' => 'FA-OWNER-B-R2', 'branch_id' => $branchB->id, 'status' => 'excellent', 'value' => '1.00']);
        $destinationB = Branch::factory()->create(['asab_company_id' => $branchB->asab_company_id, 'asab_brand_id' => $branchB->asab_brand_id]);
        $transferB = app(TransferDisposalService::class)->create([
            'type' => 'transfer_to_branch', 'branchId' => $destinationB->id,
            'assets' => [['assetId' => $assetB->id, 'transferReason' => 'Other owner transfer']],
        ], $managerB);
        $transferItemB = $transferB->items()->firstOrFail();
        $transferB->update(['status' => 'approved', 'approved_at' => now()]);
        $transferItemB->update(['status' => 'pending_final_approval', 'dest_decided_by_id' => $managerB->id, 'dest_decided_at' => now()]);

        $modificationA = ModificationRequest::create([
            'asset_id' => $assetA->id, 'branch_id' => $branchA->id, 'requested_by_id' => $managerA->id,
            'status' => 'pending', 'new_status' => 'problem', 'reason' => 'Owner isolation regression', 'next_action' => 'halt', 'approval_request_owner_note' => 'Owner note A',
        ]);
        $modificationB = ModificationRequest::create([
            'asset_id' => $assetB->id, 'branch_id' => $branchB->id, 'requested_by_id' => $managerB->id,
            'status' => 'pending', 'new_status' => 'problem', 'reason' => 'Other owner', 'next_action' => 'halt', 'approval_request_owner_note' => 'Owner note B',
        ]);

        $this->actingAs($ownerA, 'sanctum')->getJson('/api/brand-owner/fixed-assets/requests/transfer')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($ownerA, 'sanctum')->getJson('/api/brand-owner/fixed-assets/requests/transfer/'.$transferItemA->id)->assertOk();
        $this->actingAs($ownerA, 'sanctum')->getJson('/api/brand-owner/fixed-assets/requests/transfer/'.$transferItemB->id)->assertNotFound();
        $this->actingAs($ownerA, 'sanctum')->postJson('/api/brand-owner/fixed-assets/requests/transfer/'.$transferItemB->id.'/approve')->assertNotFound();
        $this->actingAs($ownerA, 'sanctum')->postJson('/api/brand-owner/fixed-assets/requests/transfer/'.$transferItemB->id.'/reject', ['reason' => 'Unauthorized scope'])->assertNotFound();
        $this->actingAs($ownerA, 'sanctum')->getJson('/api/brand-owner/fixed-assets/requests/modification')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($ownerA, 'sanctum')->getJson('/api/brand-owner/fixed-assets/requests/modification/'.$modificationB->id)->assertNotFound();
        $this->actingAs($ownerA, 'sanctum')->postJson('/api/brand-owner/fixed-assets/requests/modification/'.$modificationB->id.'/approve')->assertNotFound();
        $this->actingAs($ownerA, 'sanctum')->postJson('/api/brand-owner/fixed-assets/requests/modification/'.$modificationB->id.'/reject', ['reason' => 'Unauthorized scope'])->assertNotFound();
        $this->actingAs($ownerB, 'sanctum')->getJson('/api/brand-owner/fixed-assets/requests/transfer')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($ownerB, 'sanctum')->getJson('/api/brand-owner/fixed-assets/requests/modification')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_ordinary_condition_approval_updates_physical_status_and_timeline_without_financial_movement(): void
    {
        $company = AsabCompany::create(['name' => 'FA Condition', 'plan' => 'Basic', 'status' => 'active']);
        $branch = Branch::factory()->create(['asab_company_id' => $company->id, 'name' => 'Condition branch']);
        $manager = BranchManager::factory()->create(['branch_id' => $branch->id]);
        $asset = FixedAsset::create([
            'name' => 'Condition asset', 'code' => 'FA-COND-01', 'branch_id' => $branch->id,
            'status' => 'excellent', 'value' => '99.00',
        ]);
        $request = ModificationRequest::create([
            'asset_id' => $asset->id,
            'branch_id' => $branch->id,
            'requested_by_id' => $manager->id,
            'status' => 'pending',
            'new_status' => 'problem',
            'reason' => 'Physical inspection found a defect',
            'next_action' => 'halt',
            'approval_request_owner_note' => 'Condition review only',
        ]);
        $owner = BrandOwner::create([
            'name' => 'Condition owner', 'email' => 'fa-condition-owner@example.test',
            'password' => 'secret-password', 'is_active' => true, 'status' => 'active',
        ]);
        $this->linkBrandOwner($owner, $branch);
        $movementCount = DB::table('asab_employee_movements')->count();

        app(BrandOwnerFixedAssetsModificationService::class)->approve($request->id, $owner);

        $this->assertSame('problem', $asset->fresh()->status->value);
        $this->assertSame('approved', $request->fresh()->status->value);
        $this->assertSame(1, $asset->timelines()->where('name', 'like', 'Physical condition updated:%')->count());
        $this->assertSame($movementCount, DB::table('asab_employee_movements')->count());
    }

    public function test_read_only_head_accountant_cannot_transfer_custody(): void
    {
        $company = AsabCompany::create(['name' => 'FA Auth', 'plan' => 'Basic', 'status' => 'active']);
        $branch = Branch::factory()->create(['asab_company_id' => $company->id, 'name' => 'Auth branch']);
        $employee = Employee::create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'emp_number' => 'AUTH-01', 'name' => 'Employee', 'role' => 'staff', 'status' => 'active',
        ]);
        $asset = Asset::create([
            'company_id' => $company->id, 'public_id' => 'FA-AUTH-01', 'name' => 'Protected asset',
            'branch_id' => $branch->id, 'cost' => 12345, 'status' => 'active', 'custodian' => 'Old custodian',
        ]);
        $head = AsabUser::create([
            'company_id' => $company->id, 'name' => 'Read-only head', 'email' => 'fa-head@example.test',
            'password' => 'secret-password', 'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $head->id, 'role_key' => 'head', 'scope' => 'all']);
        CompanyUser::create([
            'company_id' => $company->id, 'user_id' => $head->id, 'role_key' => 'head', 'status' => 'active',
        ]);

        $this->actingAs($head, 'sanctum')->postJson("/api/v1/accountant/assets/{$asset->id}/custody-transfer", [
            'fromEmployeeId' => null,
            'employeeId' => $employee->id,
            'reason' => 'Should be forbidden',
            'requestKey' => 'a772dc9e-2bc0-4eb1-8ae2-99cd63b7849a',
        ])->assertForbidden();

        $this->assertSame(0, \Modules\Admin\Models\AssetCustodyTransfer::count());
        $this->assertNull($asset->fresh()->custodian_employee_id);
        $this->assertSame('Old custodian', $asset->fresh()->custodian);
    }

    public function test_existing_handover_retains_parties_signatures_asset_reference_and_server_timestamps(): void
    {
        $company = AsabCompany::create(['name' => 'FA Handover', 'plan' => 'Basic', 'status' => 'active']);
        $branch = Branch::factory()->create(['asab_company_id' => $company->id, 'name' => 'Handover branch']);
        $sender = BranchManager::factory()->create(['branch_id' => $branch->id, 'name' => 'Sender']);
        $recipient = Cashier::factory()->create(['branch_id' => $branch->id, 'name' => 'Recipient']);
        $zone = AssetZone::create(['name' => 'Handover zone', 'branch_id' => $branch->id, 'is_active' => true]);
        $type = AssetType::create(['name' => 'Handover equipment', 'is_active' => true]);
        $asset = FixedAsset::create([
            'name' => 'Handed over asset', 'code' => 'FA-HANDOVER-01', 'branch_id' => $branch->id,
            'zone_id' => $zone->id, 'asset_type_id' => $type->id, 'status' => 'excellent', 'value' => '321.00',
        ]);
        $service = app(HandoverService::class);
        $handover = $service->start($sender, $recipient->id, 'Custody handover', [$asset->id], []);
        $service->signReceiver($handover, $recipient);
        $service->signSender($handover->fresh(), $sender);
        $completed = $service->complete($handover->fresh(), $recipient);

        $this->assertSame('completed', $completed->status->value);
        $this->assertSame($sender->id, $completed->sender_id);
        $this->assertSame($recipient->id, $completed->recipient_id);
        $this->assertNotNull($completed->started_at);
        $this->assertNotNull($completed->completed_at);
        $this->assertSame($asset->id, $completed->items()->sole()->asset_id);
        $this->assertSame('321.00', (string) $completed->items()->sole()->value_snapshot);
        $this->assertCount(2, $completed->signatures);
        $this->assertNotNull($completed->signatures->first()->signed_at);
    }

    private function linkOwnerToExistingBrand(BrandOwner $owner, AsabCompany $company, string $brandId): void
    {
        $dashboardUser = AsabUser::create([
            'company_id' => $company->id, 'name' => $owner->name, 'email' => $owner->email,
            'password' => 'scope-password', 'status' => 'active',
        ]);
        AsabUserRole::create([
            'user_id' => $dashboardUser->id, 'role_key' => 'brand-owner', 'scope' => 'brand', 'brand_ids' => [$brandId],
        ]);
        AsabIdentityMap::create([
            'company_id' => $company->id, 'entity_type' => AsabIdentityMap::ENTITY_BRAND_OWNER,
            'dashboard_type' => 'asab_user', 'dashboard_id' => $dashboardUser->id,
            'legacy_type' => 'brand_owner', 'legacy_id' => $owner->id, 'match_method' => 'email',
            'linked_email' => $owner->email, 'source' => 'test', 'linked_at' => now(),
        ]);
    }
}
