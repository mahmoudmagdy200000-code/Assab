<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use Modules\Admin\Events\AssetAssignedToBranch;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\Asset;
use Modules\Admin\Models\CompanyUser;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\FixedAssets\Models\PendingReceipt;
use Modules\FixedAssets\Models\Attachment;
use Modules\FixedAssets\Models\FixedAsset;
use Modules\FixedAssets\Models\AssetType;
use Modules\FixedAssets\Models\AssetZone;
use Tests\TestCase;

/**
 * Meeting 2026-07-30: assigning a dashboard asset to a branch must create the
 * mobile receive request, and the manager's confirmation must stamp back onto
 * the dashboard row. Excel-uploaded assets must be visible per branch.
 */
class AssetReceiveBridgeTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $company;

    private Branch $branch;

    private BranchManager $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = AsabCompany::create(['name' => 'Co', 'plan' => 'Basic', 'status' => 'active']);
        $this->branch = Branch::factory()->create(['asab_company_id' => $this->company->id]);
        $this->manager = BranchManager::factory()->create(['branch_id' => $this->branch->id]);
    }

    private function accountant(): AsabUser
    {
        $user = AsabUser::create([
            'company_id' => $this->company->id, 'name' => 'محاسب', 'email' => uniqid().'@t.sa',
            'password' => 'secret-password', 'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $user->id, 'role_key' => 'accountant', 'scope' => 'all']);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $user->id,
            'role_key' => 'accountant',
            'status' => 'active',
        ]);

        return $user;
    }

    private function makeAsset(array $overrides = []): Asset
    {
        return Asset::withoutGlobalScope('tenant')->create(array_merge([
            'company_id' => $this->company->id,
            'public_id' => 'FA-0001',
            'name' => 'ثلاجة',
            'category' => 'معدات',
            'branch_id' => $this->branch->id,
            'cost' => 500000,
            'book_value' => 500000,
            'useful_life_months' => 60,
            'case_type' => 'acc_register',
            'status' => 'pending_branch',
            'custodian' => 'مدير الفرع',
        ], $overrides));
    }

    public function test_assigning_an_asset_creates_the_mobile_receive_request_idempotently(): void
    {
        $asset = $this->makeAsset();

        AssetAssignedToBranch::dispatch($asset);
        AssetAssignedToBranch::dispatch($asset); // retries must not duplicate

        $receipts = PendingReceipt::where('asab_asset_id', $asset->id)->get();
        $this->assertCount(1, $receipts);
        $this->assertSame('finance', $receipts[0]->source);
        $this->assertSame('pending', $receipts[0]->status);
        $this->assertSame($this->branch->id, $receipts[0]->recipient_branch_id);
        $this->assertSame('ثلاجة', $receipts[0]->asset_name);
    }

    public function test_accountant_store_endpoint_fires_the_bridge(): void
    {
        $res = $this->actingAs($this->accountant(), 'sanctum')->postJson('/api/v1/accountant/assets', [
            'name' => 'ثلاجة عرض',
            'category' => 'معدات',
            'branchId' => $this->branch->id,
            'cost' => 500000,
            'usefulLifeMonths' => 60,
            'custodian' => 'مدير الفرع',
        ]);

        $res->assertStatus(201);
        $this->assertSame(1, PendingReceipt::where('recipient_branch_id', $this->branch->id)->count());
    }

    public function test_accountant_registration_returns_422_for_an_active_duplicate_serial_and_allows_reuse_after_soft_delete(): void
    {
        $actor = $this->accountant();
        $payload = [
            'name' => 'Serialized asset',
            'category' => 'معدات',
            'branchId' => $this->branch->id,
            'cost' => 500000,
            'serial' => ' SERIAL-ACCOUNTANT-1 ',
        ];

        $this->actingAs($actor, 'sanctum')->postJson('/api/v1/accountant/assets', $payload)->assertCreated();
        $first = Asset::withoutGlobalScope('tenant')->where('company_id', $this->company->id)->where('serial', 'SERIAL-ACCOUNTANT-1')->firstOrFail();

        $this->actingAs($actor, 'sanctum')->postJson('/api/v1/accountant/assets', $payload)->assertStatus(422);
        $this->assertSame(1, Asset::withoutGlobalScope('tenant')->where('company_id', $this->company->id)->where('serial', 'SERIAL-ACCOUNTANT-1')->count());

        $first->delete();
        $this->actingAs($actor, 'sanctum')->postJson('/api/v1/accountant/assets', $payload)->assertCreated();
        $this->assertSame(1, Asset::withoutGlobalScope('tenant')->where('company_id', $this->company->id)
            ->where('serial', 'SERIAL-ACCOUNTANT-1')->count());
        $this->assertSame(2, Asset::withoutGlobalScope('tenant')->withTrashed()->where('company_id', $this->company->id)
            ->where('serial', 'SERIAL-ACCOUNTANT-1')->count());
    }

    public function test_mobile_confirm_stamps_the_dashboard_row(): void
    {
        $asset = $this->makeAsset();
        AssetAssignedToBranch::dispatch($asset);
        $receipt = PendingReceipt::where('asab_asset_id', $asset->id)->firstOrFail();

        $zone = \Modules\FixedAssets\Models\AssetZone::create(['name' => 'المطبخ', 'branch_id' => $this->branch->id, 'is_active' => true]);
        $type = \Modules\FixedAssets\Models\AssetType::create(['name' => 'أجهزة تبريد', 'is_active' => true]);

        $this->actingAs($this->manager, 'sanctum')
            ->post('/api/v1/branch-manager/fixed-assets/receive-assets/confirm', [
                'type' => 'from_finance',
                'items' => [[
                    'assetId' => $receipt->id,
                    'assignedZoneId' => $zone->id,
                    'assetTypeId' => $type->id,
                    'assetCount' => 1,
                    'excellentCount' => 1,
                    'needAttentionCount' => 0,
                    'problemCount' => 0,
                    'image' => \Illuminate\Http\UploadedFile::fake()->image('fridge.jpg'),
                ]],
            ])
            ->assertSuccessful();

        $asset->refresh();
        $this->assertSame('pending_accountant', $asset->status);
        $this->assertSame($this->manager->id, $asset->received_by_id);
        $this->assertNotNull($asset->received_at);
        $this->assertSame('received', $receipt->fresh()->status);
    }

    public function test_first_received_asset_codes_can_repeat_across_companies_without_random_suffixes(): void
    {
        Storage::fake('local');

        $first = $this->makeAsset(['public_id' => 'FA-0001', 'serial' => 'RECEIVE-A']);
        AssetAssignedToBranch::dispatch($first);
        $firstReceipt = PendingReceipt::where('asab_asset_id', $first->id)->firstOrFail();

        $otherCompany = AsabCompany::create(['name' => 'Receive Co 2', 'plan' => 'Basic', 'status' => 'active']);
        $otherBranch = Branch::factory()->create(['asab_company_id' => $otherCompany->id]);
        $otherManager = BranchManager::factory()->create(['branch_id' => $otherBranch->id]);
        $second = Asset::withoutGlobalScope('tenant')->create([
            'company_id' => $otherCompany->id,
            'public_id' => 'FA-0001',
            'name' => 'Second company first asset',
            'category' => 'معدات',
            'branch_id' => $otherBranch->id,
            'cost' => 500000,
            'book_value' => 500000,
            'useful_life_months' => 60,
            'case_type' => 'acc_register',
            'status' => 'pending_branch',
        ]);
        AssetAssignedToBranch::dispatch($second);
        $secondReceipt = PendingReceipt::where('asab_asset_id', $second->id)->firstOrFail();

        $confirm = function (BranchManager $manager, Branch $branch, PendingReceipt $receipt): void {
            $zone = AssetZone::create(['name' => 'Store', 'branch_id' => $branch->id, 'is_active' => true]);
            $type = AssetType::create(['name' => 'Equipment', 'is_active' => true]);
            $this->actingAs($manager, 'sanctum')->post('/api/v1/branch-manager/fixed-assets/receive-assets/confirm', [
                'type' => 'from_finance',
                'items' => [[
                    'assetId' => $receipt->id,
                    'assignedZoneId' => $zone->id,
                    'assetTypeId' => $type->id,
                    'assetCount' => 1,
                    'excellentCount' => 1,
                    'needAttentionCount' => 0,
                    'problemCount' => 0,
                    'image' => UploadedFile::fake()->image('received.jpg'),
                ]],
            ])->assertSuccessful();
        };

        $confirm($this->manager, $this->branch, $firstReceipt);
        $confirm($otherManager, $otherBranch, $secondReceipt);

        $firstFixedAsset = FixedAsset::where('asab_asset_id', $first->id)->firstOrFail();
        $secondFixedAsset = FixedAsset::where('asab_asset_id', $second->id)->firstOrFail();
        $this->assertSame('FA-0001', $firstFixedAsset->code);
        $this->assertSame('FA-0001', $secondFixedAsset->code);
        $this->assertSame($this->company->id, $firstFixedAsset->company_id);
        $this->assertSame($otherCompany->id, $secondFixedAsset->company_id);
    }

    public function test_fixed_asset_company_scope_migration_backfills_historical_ownership_and_legacy_scope(): void
    {
        $migrationPath = base_path('Modules/FixedAssets/database/migrations/2026_12_13_000001_scope_fixed_asset_codes_to_company.php');
        $migration = require $migrationPath;
        $migration->down();

        $otherCompany = AsabCompany::create(['name' => 'Historical company B', 'plan' => 'Basic', 'status' => 'active']);
        $branchCompany = Branch::factory()->create(['asab_company_id' => $otherCompany->id]);
        $unlinkedBranch = Branch::factory()->create();
        $linkedAsset = Asset::withoutGlobalScope('tenant')->create([
            'company_id' => $this->company->id,
            'public_id' => 'FA-HIST-LINKED',
            'name' => 'Linked historical asset',
            'category' => 'equipment',
            'branch_id' => $this->branch->id,
            'cost' => 1000,
            'book_value' => 1000,
            'useful_life_months' => 60,
            'status' => 'pending_branch',
        ]);

        $legacyRows = [
            ['name' => 'Linked', 'code' => 'FA-HIST-LINKED', 'branch_id' => $this->branch->id, 'asab_asset_id' => $linkedAsset->id],
            ['name' => 'Branch linked', 'code' => 'FA-HIST-BRANCH', 'branch_id' => $branchCompany->id, 'asab_asset_id' => null],
            ['name' => 'Unresolved', 'code' => 'FA-HIST-LEGACY', 'branch_id' => $unlinkedBranch->id, 'asab_asset_id' => null],
        ];
        $legacyIds = [];
        foreach ($legacyRows as $row) {
            $id = (string) \Illuminate\Support\Str::uuid();
            $legacyIds[$row['name']] = $id;
            DB::table('fixed_assets')->insert([
                'id' => $id,
                'asab_asset_id' => $row['asab_asset_id'],
                'name' => $row['name'],
                'code' => $row['code'],
                'branch_id' => $row['branch_id'],
                'status' => 'excellent',
                'value' => 100,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $migration->up();
        $this->assertTrue(Schema::hasIndex('fixed_assets', 'fixed_assets_company_code_unique', 'unique'));
        $this->assertTrue(Schema::hasIndex('asab_assets', 'asab_assets_company_serial_unique', 'unique'));
        $this->assertContains('active_serial', Schema::getColumnListing('asab_assets'));
        $this->assertSame($this->company->id, DB::table('fixed_assets')->where('id', $legacyIds['Linked'])->value('company_id'));
        $this->assertSame($otherCompany->id, DB::table('fixed_assets')->where('id', $legacyIds['Branch linked'])->value('company_id'));
        $this->assertSame(\Modules\FixedAssets\Services\FixedAssetCompanyResolver::LEGACY_SCOPE,
            DB::table('fixed_assets')->where('id', $legacyIds['Unresolved'])->value('company_id'));

        $insertScoped = function (string $companyId, string $branchId, string $code): void {
            DB::table('fixed_assets')->insert([
                'id' => (string) \Illuminate\Support\Str::uuid(),
                'company_id' => $companyId,
                'name' => 'Scoped uniqueness probe',
                'code' => $code,
                'branch_id' => $branchId,
                'status' => 'excellent',
                'value' => 100,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        };
        $insertScoped($this->company->id, $this->branch->id, 'FA-SCOPED-REPEAT');
        $insertScoped($otherCompany->id, $branchCompany->id, 'FA-SCOPED-REPEAT');
        $this->expectException(\Illuminate\Database\QueryException::class);
        $insertScoped($this->company->id, $this->branch->id, 'FA-SCOPED-REPEAT');
    }

    public function test_branch_register_lists_dashboard_assets_in_sar_and_is_branch_scoped(): void
    {
        $this->makeAsset();
        $foreignBranch = Branch::factory()->create(['asab_company_id' => $this->company->id]);
        $this->makeAsset(['branch_id' => $foreignBranch->id, 'public_id' => 'FA-0002', 'name' => 'فريزر']);

        $res = $this->actingAs($this->manager, 'sanctum')
            ->getJson('/api/v1/branch-manager/fixed-assets/register');

        $res->assertStatus(200);
        $rows = $res->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame('ثلاجة', $rows[0]['name']);
        $this->assertEquals(5000.0, $rows[0]['cost'], 'halalas must convert to SAR at the mobile boundary');
    }

    public function test_first_mobile_asset_registration_is_company_scoped_and_failed_duplicate_has_no_orphans(): void
    {
        Storage::fake('local');

        $register = function (BranchManager $manager, string $name) {
            return $this->actingAs($manager, 'sanctum')->post('/api/v1/branch-manager/fixed-assets/register', [
                'name' => $name,
                'costHalalas' => 12500,
                'serial' => 'SERIAL-COMPANY-SCOPE',
                'assetImage' => UploadedFile::fake()->image('asset.jpg'),
                'invoiceImage' => UploadedFile::fake()->image('invoice.jpg'),
            ]);
        };

        $firstResponse = $register($this->manager, 'First company asset');
        $firstResponse->assertCreated()->assertJsonPath('data.publicId', 'FA-0001');

        $otherCompany = AsabCompany::create(['name' => 'Second Co', 'plan' => 'Basic', 'status' => 'active']);
        $otherBranch = Branch::factory()->create(['asab_company_id' => $otherCompany->id]);
        $otherManager = BranchManager::factory()->create(['branch_id' => $otherBranch->id]);
        $secondResponse = $register($otherManager, 'Second company asset');
        $secondResponse->assertCreated()->assertJsonPath('data.publicId', 'FA-0001');

        $this->assertSame(2, Asset::withoutGlobalScopes()->where('public_id', 'FA-0001')->count());
        $this->assertSame(2, FixedAsset::where('code', 'FA-0001')->count());
        $this->assertSame(2, Asset::withoutGlobalScopes()->where('serial', 'SERIAL-COMPANY-SCOPE')->count());
        $this->assertSame(4, Attachment::count());
        $this->assertSame(4, count(Storage::disk('local')->allFiles('fixed-assets')));

        $duplicateResponse = $register($this->manager, 'Duplicate serial must be rejected');
        $duplicateResponse->assertStatus(422);
        $this->assertSame(2, Asset::withoutGlobalScopes()->where('public_id', 'FA-0001')->count());
        $this->assertSame(2, FixedAsset::where('code', 'FA-0001')->count());
        $this->assertSame(4, Attachment::count());
        $this->assertSame(4, count(Storage::disk('local')->allFiles('fixed-assets')));
    }
}
