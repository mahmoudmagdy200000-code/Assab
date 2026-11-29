<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;
use Modules\Admin\Models\AsabCompany;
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

class FixedAssetsStage2TransferTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_approved_mobile_receipt_atomically_mirrors_dashboard_asset_and_history(): void
    {
        $company = AsabCompany::create(['name' => 'FA Stage 2', 'plan' => 'Basic', 'status' => 'active']);
        $brandId = (string) \Illuminate\Support\Str::uuid();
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
}
