<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabIdentityMap;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\InventoryCatalogItem;
use Modules\Admin\Services\IdentityMapService;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\BrandOwner\Models\BrandOwner;
use Modules\Custody\Models\CustodyTransaction;
use Modules\Custody\Services\CustodyBalanceService;
use Modules\Inventory\Models\InventoryMonthlyCost;
use Modules\Purchase\Models\BranchItem;
use Modules\Purchase\Models\Item;
use Tests\TestCase;

/**
 * Wave 8 G25:
 * Isolated test for double-importing opening balances (cash & inventory + branch setup)
 * with an invalid row:
 *   - Asserts single opening balance per item (no doubling on re-import)
 *   - Asserts explicit row-level error reporting for invalid rows
 *   - Asserts cash custody and inventory balances remain exact after double-import.
 */
class Wave8G25OpeningBalanceImportTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $company;

    private AsabBrand $brand;

    private Branch $branch;

    private AsabUser $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        DB::statement('PRAGMA defer_foreign_keys = ON');

        $this->company = AsabCompany::create([
            'name' => 'Wave 8 G25 Co',
            'plan' => 'Professional',
            'status' => 'active',
        ]);
        $this->brand = AsabBrand::create([
            'company_id' => $this->company->id,
            'name' => 'Wave 8 G25 Brand',
            'sub_status' => 'active',
            'status' => 'active',
        ]);
        $this->branch = Branch::factory()->create([
            'name' => 'G25 Branch',
            'asab_brand_id' => $this->brand->id,
            'asab_company_id' => $this->company->id,
        ]);
        $this->admin = AsabUser::create([
            'company_id' => $this->company->id,
            'name' => 'G25 Admin',
            'email' => 'g25-admin@erp.test',
            'password' => 'synthetic-test-password',
            'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $this->admin->id, 'role_key' => 'admin', 'scope' => 'all', 'branch_ids' => []]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'role_key' => 'admin',
            'status' => 'active',
        ]);
    }

    public function test_g25_double_importing_inventory_and_users_with_invalid_row_does_not_double_balances_and_reports_errors(): void
    {
        // 1. Inventory catalog + branch_item double-import with invalid rows (blank name + negative cost)
        $rawMaterialsCsv = "\xEF\xBB\xBF"
            ."رمز المادة,اسم المادة,التصنيف,اسم الفئة,وحدة القياس,التكلفة\n"
            ."RM-G25-01,دقيق أبيض,مواد جافة,دقيق,kg,12.50\n"
            ."RM-G25-02,سكر ناعم,مواد جافة,سكر,kg,8.00\n"
            ."RM-G25-BAD1,,مواد جافة,دقيق,kg,5.00\n"
            ."RM-G25-BAD2,ملح خاطئ,مواد جافة,ملح,kg,-4.00\n";

        $firstUpload = $this->actingAs($this->admin, 'sanctum')
            ->post('/api/v1/admin/brands/'.$this->brand->id.'/upload/raw-materials', [
                'file' => UploadedFile::fake()->createWithContent('raw1.csv', $rawMaterialsCsv),
            ])
            ->assertOk()
            ->json();

        $this->assertSame(2, (int) $firstUpload['rowsImported']);
        $this->assertCount(2, $firstUpload['errors'] ?? []);

        // Re-import the exact same inventory catalog CSV (double-import)
        $secondUpload = $this->actingAs($this->admin, 'sanctum')
            ->post('/api/v1/admin/brands/'.$this->brand->id.'/upload/raw-materials', [
                'file' => UploadedFile::fake()->createWithContent('raw2.csv', $rawMaterialsCsv),
            ])
            ->assertOk()
            ->json();

        $this->assertSame(2, (int) $secondUpload['rowsImported']);
        $this->assertCount(2, $secondUpload['errors'] ?? []);

        // Single catalog row per valid item + zero corrupt rows persisted (no doubling)
        $this->assertSame(2, InventoryCatalogItem::where('brand_id', $this->brand->id)->count());
        $this->assertSame(0, InventoryCatalogItem::where('brand_id', $this->brand->id)->where('name', '')->count());
        $this->assertSame(0, InventoryCatalogItem::where('brand_id', $this->brand->id)->where('unit_price', '<', 0)->count());
        $this->assertSame(2, BranchItem::where('branch_id', $this->branch->id)->count());

        // 2. Users import with an invalid row aborts atomically (422) and reports explicit row error
        $invalidUsersCsv = "name,email,role,companyId,branch_ids\n"
            ."Branch Mgr,g25-mgr@erp.test,branch,{$this->company->id},{$this->branch->id}\n"
            .",invalid-email-row,branch,{$this->company->id},{$this->branch->id}\n";

        $invalidRes = $this->actingAs($this->admin, 'sanctum')
            ->post('/api/v1/admin/users/import', [
                'file' => UploadedFile::fake()->createWithContent('users_invalid.csv', $invalidUsersCsv),
                'sendLoginEmail' => false,
            ])
            ->assertStatus(422)
            ->json();

        $this->assertSame(0, AsabUser::where('email', 'g25-mgr@erp.test')->count());
        $this->assertNotEmpty($invalidRes['error']['details']['errors'] ?? []);
        $this->assertSame(3, (int) $invalidRes['error']['details']['errors'][0]['row']);

        // Double-importing valid users CSV skips duplicates cleanly
        $validUsersCsv = "name,email,role,companyId,branch_ids\n"
            ."Branch Mgr,g25-mgr@erp.test,branch,{$this->company->id},{$this->branch->id}\n";

        $firstUsers = $this->actingAs($this->admin, 'sanctum')
            ->post('/api/v1/admin/users/import', [
                'file' => UploadedFile::fake()->createWithContent('users1.csv', $validUsersCsv),
                'sendLoginEmail' => false,
            ])
            ->assertStatus(200)
            ->json();

        $this->assertSame(1, (int) $firstUsers['imported']);

        $secondUsers = $this->actingAs($this->admin, 'sanctum')
            ->post('/api/v1/admin/users/import', [
                'file' => UploadedFile::fake()->createWithContent('users2.csv', $validUsersCsv),
                'sendLoginEmail' => false,
            ])
            ->assertStatus(200)
            ->json();

        $this->assertSame(0, (int) $secondUsers['imported']);
        $this->assertSame(1, (int) $secondUsers['skipped']);
        $this->assertSame(1, AsabUser::where('email', 'g25-mgr@erp.test')->count());
    }

    public function test_g25_cash_and_inventory_opening_balances_are_idempotent_on_double_import_and_reject_invalid_rows(): void
    {
        $flour = Item::create(['name' => 'G25 Flour', 'code' => 'G25-FLR', 'unit_of_measurement' => 'kg']);

        $accountant = AsabUser::create([
            'company_id' => $this->company->id,
            'name' => 'G25 Accountant',
            'email' => 'g25-acc@erp.test',
            'password' => 'synthetic-test-password',
            'status' => 'active',
        ]);
        AsabUserRole::create([
            'user_id' => $accountant->id,
            'role_key' => 'accountant',
            'scope' => 'branch',
            'branch_ids' => [$this->branch->id],
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $accountant->id,
            'role_key' => 'accountant',
            'status' => 'active',
        ]);

        $manager = BranchManager::factory()->create([
            'branch_id' => $this->branch->id,
            'is_active' => true,
            'status' => 'active',
        ]);

        $brandOwner = BrandOwner::create([
            'name' => 'G25 Brand Owner',
            'email' => 'g25-owner@erp.test',
            'phone' => '0500000777',
            'password' => 'synthetic-test-password',
            'is_active' => true,
            'is_first_login' => false,
            'status' => 'active',
        ]);
        $ownerUser = AsabUser::create([
            'company_id' => $this->company->id,
            'name' => $brandOwner->name,
            'email' => $brandOwner->email,
            'password' => 'synthetic-test-password',
            'status' => 'active',
        ]);
        $ownerRole = AsabUserRole::create([
            'user_id' => $ownerUser->id,
            'role_key' => 'brand-owner',
            'scope' => 'brand',
            'branch_ids' => [],
        ]);
        $ownerRole->forceFill(['brand_ids' => [$this->brand->id]])->save();
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $ownerUser->id,
            'role_key' => 'brand-owner',
            'status' => 'active',
        ]);
        app(IdentityMapService::class)->link(
            AsabIdentityMap::ENTITY_BRAND_OWNER,
            'asab_user',
            (string) $ownerUser->id,
            'brand_owner',
            (string) $brandOwner->id,
            $this->company->id,
            'email',
            $brandOwner->email,
        );

        // 1. Cash custody opening balance: invalid negative amount is rejected (422)
        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/custody/request-cashin', [
                'requestedAmount' => -1000,
                'purpose' => 'Invalid opening cash balance',
                'preferredReceiptMethod' => 'bank_transfer',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['requestedAmount']);

        // Valid cash custody opening funding through the real request -> approve -> execute -> confirm-receipt flow
        $cashReqRes = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/custody/request-cashin', [
                'requestedAmount' => 5000,
                'purpose' => 'Opening cash balance',
                'preferredReceiptMethod' => 'bank_transfer',
            ])
            ->assertCreated();
        $cashReqId = (string) $cashReqRes->json('data.requestId');

        $this->actingAs($brandOwner, 'sanctum')
            ->postJson("/api/custody/requests/{$cashReqId}/approve")
            ->assertOk();

        $this->actingAs($accountant, 'sanctum')
            ->post('/api/custody/requests/'.$cashReqId.'/execute', [
                'transferReference' => 'OPENING-CASH-'.$this->branch->id,
                'proof' => UploadedFile::fake()->create('g25_opening_proof.pdf', 20, 'application/pdf'),
            ], ['Accept' => 'application/json'])
            ->assertOk();

        $this->actingAs($manager, 'sanctum')
            ->postJson("/api/custody/requests/{$cashReqId}/confirm-receipt")
            ->assertOk();

        // Re-confirming receipt (double-import / replay) fails closed without doubling the balance
        $this->actingAs($manager, 'sanctum')
            ->postJson("/api/custody/requests/{$cashReqId}/confirm-receipt")
            ->assertStatus(422);

        $this->assertEquals(5000.0, app(CustodyBalanceService::class)->getCustodyBalance($manager->id, $this->branch->id));
        $this->assertSame(1, CustodyTransaction::where('branch_id', $this->branch->id)->count());

        // 2. Inventory opening balance: invalid negative openingQty is rejected (422)
        $invInvalidRes = $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/accountant/inventory/monthly-costs/recalculate', [
                'branchId' => $this->branch->id,
                'itemId' => $flour->id,
                'yearMonth' => '2026-12',
                'openingQty' => -5.0,
                'openingValueHalalas' => 25000,
            ])
            ->assertStatus(422)
            ->json();
        $this->assertArrayHasKey('openingQty', $invInvalidRes['error']['details'] ?? []);

        // Valid inventory opening balance imported twice via the real monthly-costs/recalculate endpoint
        $invPayload = [
            'branchId' => $this->branch->id,
            'itemId' => $flour->id,
            'yearMonth' => '2026-12',
            'openingQty' => 25.0,
            'openingValueHalalas' => 25000,
        ];

        $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/accountant/inventory/monthly-costs/recalculate', $invPayload)
            ->assertOk();

        $this->actingAs($accountant, 'sanctum')
            ->postJson('/api/v1/accountant/inventory/monthly-costs/recalculate', $invPayload)
            ->assertOk();

        $monthlyCosts = InventoryMonthlyCost::where('company_id', $this->company->id)
            ->where('branch_id', $this->branch->id)
            ->where('item_id', $flour->id)
            ->where('year_month', '2026-12')
            ->get();

        $this->assertCount(1, $monthlyCosts);
        $this->assertEquals(25.0, (float) $monthlyCosts->first()->opening_qty);
        $this->assertSame(25000, (int) $monthlyCosts->first()->opening_value_halalas);
        $this->assertSame(1000, (int) $monthlyCosts->first()->unit_cost_halalas);
    }
}
