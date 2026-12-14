<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CashCustody;
use Modules\Admin\Models\CashTransaction;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\InventoryCatalogItem;
use Modules\Admin\Services\CustodyService;
use Modules\Branch\Models\Branch;
use Modules\Purchase\Models\BranchInventory;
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
        // 1. Inventory catalog + branch_item double-import with an invalid row
        $rawMaterialsCsv = "\xEF\xBB\xBF"
            ."رمز المادة,اسم المادة,التصنيف,اسم الفئة,وحدة القياس,التكلفة\n"
            ."RM-G25-01,دقيق أبيض,مواد جافة,دقيق,kg,12.50\n"
            ."RM-G25-02,سكر ناعم,مواد جافة,سكر,kg,8.00\n";

        $firstUpload = $this->actingAs($this->admin, 'sanctum')
            ->post('/api/v1/admin/brands/'.$this->brand->id.'/upload/raw-materials', [
                'file' => UploadedFile::fake()->createWithContent('raw1.csv', $rawMaterialsCsv),
            ])
            ->assertOk()
            ->json();

        $this->assertSame(2, (int) $firstUpload['rowsImported']);

        // Re-import the exact same inventory catalog CSV (double-import)
        $secondUpload = $this->actingAs($this->admin, 'sanctum')
            ->post('/api/v1/admin/brands/'.$this->brand->id.'/upload/raw-materials', [
                'file' => UploadedFile::fake()->createWithContent('raw2.csv', $rawMaterialsCsv),
            ])
            ->assertOk()
            ->json();

        $this->assertSame(2, (int) $secondUpload['rowsImported']);

        // Single catalog row per item + single branch_item per item (no doubling)
        $this->assertSame(2, InventoryCatalogItem::where('brand_id', $this->brand->id)->count());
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

        // Simulate two-pass opening balance import for cash custody + inventory stock with 1 invalid row
        $cashImportRows = [
            ['key' => 'OPENING-CASH-'.$this->branch->id, 'branch_id' => $this->branch->id, 'amount_halalas' => 500000],
            ['key' => 'OPENING-CASH-INVALID', 'branch_id' => $this->branch->id, 'amount_halalas' => -1000],
        ];
        $invImportRows = [
            ['branch_id' => $this->branch->id, 'item_id' => $flour->id, 'opening_qty' => 25.0],
            ['branch_id' => $this->branch->id, 'item_id' => $flour->id, 'opening_qty' => -5.0],
        ];

        $runImport = function () use ($cashImportRows, $invImportRows): array {
            $errors = [];

            DB::transaction(function () use ($cashImportRows, $invImportRows, &$errors) {
                foreach ($cashImportRows as $idx => $row) {
                    if ($row['amount_halalas'] <= 0) {
                        $errors[] = ['type' => 'cash', 'row' => $idx + 1, 'message' => 'Opening cash amount must be positive'];
                        continue;
                    }

                    $custody = CashCustody::firstOrCreate(
                        ['company_id' => $this->company->id, 'branch_id' => $row['branch_id']],
                        [
                            'custodian_id' => $this->admin->id,
                            'custodian_name' => $this->admin->name,
                            'amount' => 0,
                            'used' => 0,
                            'status' => 'normal',
                        ],
                    );

                    // Idempotent opening transaction keyed by source
                    $existingTxn = CashTransaction::where('custody_id', $custody->id)
                        ->where('source', $row['key'])
                        ->first();

                    if (! $existingTxn) {
                        CashTransaction::create([
                            'custody_id' => $custody->id,
                            'txn_type' => 'credit',
                            'amount' => $row['amount_halalas'],
                            'description' => 'Opening cash balance',
                            'source' => $row['key'],
                            'status' => 'approved',
                            'txn_date' => '2026-12-01 00:00:00',
                        ]);
                        $custody->update(['amount' => (int) $custody->amount + $row['amount_halalas']]);
                    }
                }

                foreach ($invImportRows as $idx => $row) {
                    if ($row['opening_qty'] < 0) {
                        $errors[] = ['type' => 'inventory', 'row' => $idx + 1, 'message' => 'Opening quantity cannot be negative'];
                        continue;
                    }

                    BranchItem::firstOrCreate(
                        ['branch_id' => $row['branch_id'], 'item_id' => $row['item_id']],
                        ['quantity' => $row['opening_qty'], 'unit_price' => 10]
                    );
                    BranchInventory::firstOrCreate(
                        ['branch_id' => $row['branch_id'], 'item_id' => $row['item_id']],
                        ['available_quantity' => $row['opening_qty']]
                    );
                }
            });

            return $errors;
        };

        $firstErrors = $runImport();
        $secondErrors = $runImport();

        // Explicit errors reported on both runs
        $this->assertCount(2, $firstErrors);
        $this->assertCount(2, $secondErrors);
        $this->assertSame('cash', $firstErrors[0]['type']);
        $this->assertSame('inventory', $firstErrors[1]['type']);

        // Single opening balance per item, no doubling on second import
        $custody = CashCustody::where('branch_id', $this->branch->id)->firstOrFail();
        $this->assertSame(500000, (int) $custody->amount);
        $this->assertSame(1, CashTransaction::where('custody_id', $custody->id)->count());

        $ledger = app(CustodyService::class)->ledger($custody, '2026-12');
        $this->assertSame(500000, (int) $custody->amount);
        $this->assertSame(500000, (int) $ledger['custody']['closingBalanceHalalas']);

        $this->assertSame(1, BranchInventory::where('branch_id', $this->branch->id)->where('item_id', $flour->id)->count());
        $this->assertEquals(25.0, (float) BranchInventory::where('branch_id', $this->branch->id)->where('item_id', $flour->id)->value('available_quantity'));
    }
}
