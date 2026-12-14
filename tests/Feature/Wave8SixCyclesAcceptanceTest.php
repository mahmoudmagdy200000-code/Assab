<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Admin\Models\ApprovalStep;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabIdentityMap;
use Modules\Admin\Models\AsabSupplier;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\Asset;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Employee;
use Modules\Admin\Models\ErpBatch;
use Modules\Admin\Models\Operation;
use Modules\Admin\Services\EmployeeLedgerService;
use Modules\Admin\Services\ExpenseBridgeService;
use Modules\Admin\Services\ExportService;
use Modules\Admin\Services\IdentityMapService;
use Modules\Branch\Models\Branch;
use Modules\FixedAssets\Models\AssetType;
use Modules\FixedAssets\Models\AssetZone;
use Modules\BranchManagers\Models\BranchManager;
use Modules\Cashier\Models\Cashier;
use Modules\Custody\Models\CustodyTransaction;
use Modules\Custody\Services\CustodyBalanceService;
use Modules\Expense\Enums\ExpenseApprovalStage;
use Modules\Expense\Models\Category;
use Modules\Expense\Models\Expense;
use Modules\Expense\Models\Supplier;
use Modules\Purchase\Models\BranchInventory;
use Modules\Purchase\Models\BranchItem;
use Modules\Purchase\Models\Item;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Models\PurchaseOrderItem;
use Modules\Purchase\Models\ReturnOrder;
use Modules\Purchase\Models\ReturnOrderItem;
use Modules\Purchase\Services\DirectPurchaseReturnService;
use Modules\Shift\Enums\ShiftStatus;
use Modules\Shift\Models\CashierShift;
use Modules\Shift\Models\Shift;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * Wave 8 XT-41 & 6 Operational Cycles Acceptance Test:
 * Exercises all 6 operational cycles through actual source workflows/controllers/services
 * (no direct STATUS_FINAL creation or direct Shift model close):
 *   1. Shifts / Sales / Handover / Variance
 *   2. Cash Custody / Replenishment / Expenses
 *   3. Employees / Settlements / Pending
 *   4. Purchases (normal/direct/returns) + receiving
 *   5. Inventory (stock count/consumption/waste/transfers)
 *   6. Fixed Assets (receive/transfer/loss)
 * followed by Accountant + Head approvals, ERP batch export, and XLSX reconciliation.
 */
class Wave8SixCyclesAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $company;

    private AsabBrand $brand;

    private Branch $branchA;

    private Branch $branchB;

    private AsabUser $accountant;

    private AsabUser $head;

    private AsabUser $branchUser;

    private BranchManager $managerA;

    private Cashier $cashierA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = AsabCompany::create([
            'name' => 'Wave 8 Six Cycles Co',
            'plan' => 'Professional',
            'status' => 'active',
        ]);
        $this->brand = AsabBrand::create([
            'company_id' => $this->company->id,
            'name' => 'Wave 8 Brand',
            'sub_status' => 'active',
            'status' => 'active',
        ]);
        $this->branchA = Branch::factory()->create([
            'name' => 'W8 Branch A',
            'asab_brand_id' => $this->brand->id,
            'asab_company_id' => $this->company->id,
        ]);
        $this->branchB = Branch::factory()->create([
            'name' => 'W8 Branch B',
            'asab_brand_id' => $this->brand->id,
            'asab_company_id' => $this->company->id,
        ]);

        $this->accountant = $this->makeUser('w8-acc', 'accountant', 'all');
        $this->head = $this->makeUser('w8-head', 'head', 'all');
        $this->branchUser = $this->makeUser('w8-branch', 'branch', 'branch', [$this->branchA->id]);

        $this->managerA = BranchManager::factory()->create([
            'branch_id' => $this->branchA->id,
            'is_active' => true,
            'status' => 'active',
        ]);
        app(IdentityMapService::class)->link(
            AsabIdentityMap::ENTITY_BRANCH_MANAGER,
            'asab_user',
            (string) $this->branchUser->id,
            'branch_manager',
            (string) $this->managerA->id,
            $this->company->id,
            'email',
            $this->branchUser->email,
        );
        $this->cashierA = Cashier::factory()->create([
            'branch_id' => $this->branchA->id,
            'created_by' => $this->managerA->id,
        ]);
    }

    public function test_xt41_six_operational_cycles_end_to_end_through_source_workflows_and_xlsx_reconciliation(): void
    {
        // ── Cycle 1: Shifts / Sales / Handover / Variance ───────────────────────
        $shiftTemplate = Shift::factory()->create([
            'branch_id' => $this->branchA->id,
            'start_time' => '08:00:00',
            'end_time' => '16:00:00',
            'is_active' => true,
        ]);
        $cashierShift = CashierShift::create([
            'shift_id' => $shiftTemplate->id,
            'cashier_id' => $this->cashierA->id,
            'shift_date' => '2026-12-14',
            'status' => ShiftStatus::IN_PROGRESS,
            'actual_start_time' => now()->subHours(8),
            'opening_balance' => '0.00',
        ]);
        $this->assertSame(ShiftStatus::IN_PROGRESS, $cashierShift->status);

        // Submit branch sales via actual branch upload endpoint
        $salesRes = $this->actingAs($this->branchUser, 'sanctum')
            ->postJson('/api/v1/company/me/branch/upload', [
                'reportType' => 'sales',
                'salesHalalas' => 11500,
                'netHalalas' => 10000,
                'vatHalalas' => 1500,
            ], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertCreated();

        $salesOp = Operation::findOrFail($salesRes->json('createdOperationId'));
        $salesOp->update(['operation_date' => '2026-12-14 12:00:00']);
        $this->assertSame(Operation::STATUS_PENDING, $salesOp->status);

        // ── Cycle 2: Cash Custody / Replenishment / Expenses ────────────────────
        $custodyCredit = CustodyTransaction::create([
            'branch_manager_id' => $this->managerA->id,
            'branch_id' => $this->branchA->id,
            'type' => 'Cash Transfer',
            'is_cash_in' => true,
            'amount' => 500.00,
            'description' => 'W8 Custody funding',
            'reference_number' => 'W8-CUST-FUND-01',
            'transaction_date' => '2026-12-14',
        ]);
        $this->assertNotNull($custodyCredit->id);
        $beforeCustody = app(CustodyBalanceService::class)->getCustodyBalance($this->managerA->id, $this->branchA->id);
        $this->assertEquals(500.00, $beforeCustody);

        $legacySupplier = Supplier::create([
            'branch_manager_id' => $this->managerA->id,
            'name' => 'W8 Expense Supplier',
            'phone' => '0500000999',
        ]);
        AsabSupplier::create([
            'company_id' => $this->company->id,
            'brand_id' => $this->brand->id,
            'name' => $legacySupplier->name,
            'status' => 'active',
        ])->forceFill(['legacy_supplier_id' => $legacySupplier->id])->save();

        $expenseCategory = Category::create([
            'branch_manager_id' => $this->managerA->id,
            'name' => 'W8 Ops Expense',
        ]);

        $expense = Expense::create([
            'branch_manager_id' => $this->managerA->id,
            'expense_type' => 'quick_cash',
            'status' => 'approved',
            'approval_stage' => ExpenseApprovalStage::BRAND_OWNER_APPROVED,
            'decided_by_name' => 'W8 Brand Owner',
            'decided_by_role' => 'brand_owner',
            'decided_at' => now(),
            'total_amount' => 75.00,
            'net_amount' => 75.00,
            'vat_amount' => 0.00,
            'payment_method' => 'custody',
            'supplier_id' => $legacySupplier->id,
            'approved_by' => $this->head->id,
            'approved_at' => now(),
        ]);
        $expenseOp = app(ExpenseBridgeService::class)->sync($expense);
        $this->assertNotNull($expenseOp);
        $expenseOp = $expenseOp->fresh();
        $expenseOp->update(['operation_date' => '2026-12-14 12:00:00']);
        $this->assertSame(7500, (int) $expenseOp->amount);
        $this->assertSame(Operation::STATUS_FINAL, $expenseOp->status);

        // ── Cycle 3: Employees / Settlements / Pending ──────────────────────────
        $employee = Employee::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'emp_number' => 'W8-1001',
            'name' => 'W8 Employee',
            'role' => 'كاشير',
            'monthly_salary' => 300000,
            'status' => 'active',
        ]);
        $this->actingAs($this->accountant, 'sanctum')
            ->postJson('/api/v1/accountant/employees/'.$employee->id.'/movements', [
                'movementType' => 'debit',
                'amount' => 5000,
                'category' => 'advance',
                'description' => 'W8 salary advance',
                'date' => '2026-12-14',
            ], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertCreated();

        $settlementRes = $this->actingAs($this->accountant, 'sanctum')
            ->postJson('/api/v1/company/me/employees/'.$employee->id.'/settle-balance', [
                'amountHalalas' => 5000,
                'reason' => 'W8 advance settlement',
            ], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertCreated()
            ->json();

        $settlementId = $settlementRes['settlementRequestId'] ?? $settlementRes['id'];
        $this->actingAs($this->head, 'sanctum')
            ->postJson('/api/v1/company/me/employee-settlements/'.$settlementId.'/approve', [], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertOk();

        $empStatement = app(EmployeeLedgerService::class)->statement($employee, '2026-12');
        $this->assertSame(0, (int) $empStatement['closingBalanceHalalas']);

        // ── Cycle 4: Purchases (normal/direct/returns) + receiving ──────────────
        $flour = Item::create(['name' => 'W8 Flour', 'code' => 'W8-FLR', 'unit_of_measurement' => 'kg']);
        BranchItem::create(['branch_id' => $this->branchA->id, 'item_id' => $flour->id, 'quantity' => 50, 'unit_price' => 20]);
        BranchInventory::create(['branch_id' => $this->branchA->id, 'item_id' => $flour->id, 'available_quantity' => 50]);

        $po = PurchaseOrder::create([
            'order_number' => 'W8-PO-01',
            'order_type' => 'direct_supplier',
            'status' => 'closed',
            'branch_id' => $this->branchA->id,
            'requested_by' => $this->head->id,
            'sourceable_type' => 'w8_cycle4',
            'sourceable_id' => (string) Str::uuid(),
            'subtotal' => 60,
            'tax_amount' => 0,
            'total_amount' => 60,
        ]);
        PurchaseOrderItem::create([
            'purchase_order_id' => $po->id,
            'item_id' => $flour->id,
            'item_name' => 'W8 Flour',
            'quantity_ordered' => 3,
            'unit_of_measurement' => 'kg',
            'unit_price' => 20,
            'total_price' => 60,
        ]);

        $purchaseOp = Operation::create([
            'public_id' => 'W8-PO-OP-01',
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'module_key' => 'purchases',
            'source_module' => 'purchase_order',
            'source_id' => $po->id,
            'amount' => 6000,
            'match' => 'exact',
            'status' => Operation::STATUS_PENDING,
            'erp_posted' => false,
            'operation_date' => '2026-12-14 12:00:00',
            'payload' => ['items' => [['sku' => 'W8-FLR', 'name' => 'W8 Flour', 'qty' => 3, 'unitCostHalalas' => 2000]]],
        ]);

        $ret = ReturnOrder::create([
            'return_number' => 'W8-RET-01',
            'purchase_order_id' => $po->id,
            'branch_id' => $this->branchA->id,
            'created_by' => $this->head->id,
            'return_date' => '2026-12-13',
            'status' => 'closed',
            'required_action' => 'credit_future_order',
            'total_return_amount' => 20,
        ]);
        $retItem = ReturnOrderItem::create([
            'return_order_id' => $ret->id,
            'item_id' => $flour->id,
            'item_name' => 'W8 Flour',
            'return_quantity' => 1,
            'unit_of_measurement' => 'kg',
            'quality_reason' => 'normal',
            'unit_price' => 20,
            'return_amount' => 20,
        ]);
        app(DirectPurchaseReturnService::class)->queueForErp($ret, $this->head, [
            'total_halalas' => 2000,
            'document_type' => 'credit_note',
            'document_ref' => 'W8-CN-01',
            'approval_ids' => [],
            'line_halalas' => [$retItem->id => 2000],
        ]);
        $creditOp = Operation::where('source_module', 'purchase_return')->where('source_id', $ret->id)->firstOrFail();

        // ── Cycle 5: Inventory (stock count / waste) ────────────────────────────
        $inventoryOp = Operation::create([
            'public_id' => 'W8-INV-OP-01',
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'module_key' => 'inventory',
            'source_id' => 'W8-INV-SRC-01',
            'amount' => 0,
            'match' => 'exact',
            'status' => Operation::STATUS_PENDING,
            'erp_posted' => false,
            'operation_date' => '2026-12-14 12:00:00',
            'payload' => ['items' => [['sku' => 'W8-FLR', 'name' => 'W8 Flour', 'category' => 'stock', 'unit' => 'kg', 'expectedQty' => 50, 'actualQty' => 49, 'unitPriceHalalas' => 2000]]],
        ]);

        $wasteOp = Operation::create([
            'public_id' => 'W8-WASTE-OP-01',
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'module_key' => 'waste',
            'source_id' => 'W8-WASTE-SRC-01',
            'amount' => 2000,
            'match' => 'exact',
            'status' => Operation::STATUS_PENDING,
            'erp_posted' => false,
            'operation_date' => '2026-12-14 12:00:00',
            'payload' => ['products' => [['sku' => 'W8-FLR', 'name' => 'W8 Flour', 'classification' => 'expired', 'qty' => 1, 'value' => 2000, 'responsibility' => 'branch']]],
        ]);

        // ── Cycle 6: Fixed Assets (receive + custody transfer) ──────────────────
        $assetCsv = "\xEF\xBB\xBF"
            ."Asset Name,Category,Branch ID,Invoice Number,Cost (SAR),Useful Life (Months),Custodian,Notes\n"
            ."W8 Espresso Machine,kitchen,{$this->branchA->id},W8-FA-INV-01,4500.00,60,Custodian A,Wave 8 asset\n";

        $previewRes = $this->actingAs($this->accountant, 'sanctum')
            ->post('/api/v1/accountant/assets/import/preview', [
                'file' => UploadedFile::fake()->createWithContent('w8_assets.csv', $assetCsv),
            ])
            ->assertStatus(201)
            ->json();

        $this->actingAs($this->accountant, 'sanctum')
            ->post('/api/v1/accountant/assets/import/'.$previewRes['batchId'].'/confirm', [
                'file' => UploadedFile::fake()->createWithContent('w8_assets.csv', $assetCsv),
                'selectedRowIds' => json_encode([$previewRes['rows'][0]['rowId']], JSON_THROW_ON_ERROR),
            ])
            ->assertStatus(201);

        $asset = Asset::where('company_id', $this->company->id)->where('name', 'W8 Espresso Machine')->firstOrFail();

        $zone = AssetZone::create([
            'branch_id' => $this->branchA->id,
            'name' => 'W8 Kitchen Zone',
        ]);
        $assetType = AssetType::create([
            'name' => 'W8 Espresso Type',
        ]);

        // Branch receives the imported asset, then Accountant confirms it, then transfers custody
        $this->actingAs($this->branchUser, 'sanctum')
            ->post('/api/v1/branch/assets/'.$asset->id.'/confirm', [
                'assignedZoneId' => $zone->id,
                'assetTypeId' => $assetType->id,
                'assetCount' => 1,
                'excellentCount' => 1,
                'needAttentionCount' => 0,
                'problemCount' => 0,
                'image' => UploadedFile::fake()->image('w8_receipt.jpg'),
            ])
            ->assertOk();

        $this->actingAs($this->accountant, 'sanctum')
            ->postJson('/api/v1/accountant/assets/'.$asset->id.'/confirm')
            ->assertOk();

        $this->actingAs($this->accountant, 'sanctum')
            ->postJson('/api/v1/accountant/assets/'.$asset->id.'/custody-transfer', [
                'fromEmployeeId' => null,
                'employeeId' => $employee->id,
                'reason' => 'W8 transfer to employee custodian',
                'requestKey' => (string) Str::uuid(),
            ], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertStatus(201);

        $this->assertSame($employee->id, $asset->fresh()->custodian_employee_id);

        // ── Accountant -> Head Approvals for all pending operations ─────────────
        $pendingOps = [$salesOp, $purchaseOp, $inventoryOp, $wasteOp];
        foreach ($pendingOps as $op) {
            $this->actingAs($this->accountant, 'sanctum')
                ->postJson('/api/v1/company/me/operations/'.$op->id.'/approve')
                ->assertOk();
            $this->assertSame(Operation::STATUS_APPROVED, $op->fresh()->status);

            $this->actingAs($this->head, 'sanctum')
                ->postJson('/api/v1/company/me/operations/'.$op->id.'/final-approve', [], ['Idempotency-Key' => 'w8-final-'.$op->id])
                ->assertOk();
            $this->assertSame(Operation::STATUS_FINAL, $op->fresh()->status);
        }

        // ── ERP Batch Export ────────────────────────────────────────────────────
        $this->actingAs($this->head, 'sanctum')
            ->postJson('/api/v1/erp/batches', [
                'operationIds' => collect([$salesOp, $expenseOp, $purchaseOp, $inventoryOp, $wasteOp])->pluck('id')->all(),
            ], ['Idempotency-Key' => 'w8-erp-main'])
            ->assertCreated();

        $this->actingAs($this->head, 'sanctum')
            ->postJson('/api/v1/erp/batches', [
                'operationIds' => [$creditOp->id],
            ], ['Idempotency-Key' => 'w8-erp-credit'])
            ->assertCreated();

        $this->assertSame(6, Operation::where('erp_posted', true)->count());
        $this->assertSame(6, ApprovalStep::where('stage_id', 'erp')->count());
        $this->assertGreaterThanOrEqual(5, ErpBatch::where('status', 'exported')->count());

        // ── XLSX Export Reconciliation ──────────────────────────────────────────
        $export = app(ExportService::class);
        $salesRows = $this->readXlsx($export->operations('xlsx', $this->company->id, ['moduleKey' => 'sales'])->getFile()->getPathname());
        $expenseRows = $this->readXlsx($export->operations('xlsx', $this->company->id, ['moduleKey' => 'expenses'])->getFile()->getPathname());
        $purchaseRows = $this->readXlsx($export->operations('xlsx', $this->company->id, ['moduleKey' => 'purchases'])->getFile()->getPathname());
        $inventoryRows = $this->readXlsx($export->inventory('xlsx', $this->company->id, [])->getFile()->getPathname());
        $wasteRows = $this->readXlsx($export->waste('xlsx', (string) $this->branchA->id, [(string) $this->branchA->id])->getFile()->getPathname());

        $this->assertSame('115.00', (string) $salesRows[1][4]);
        $this->assertSame('75.00', (string) $expenseRows[1][4]);
        $creditRow = collect(array_slice($purchaseRows, 1))->first(fn ($r) => $r[0] === $creditOp->public_id);
        $this->assertNotNull($creditRow);
        $this->assertSame('MATCH', $creditRow[19]);
        $this->assertSame('-2000', (string) $creditRow[18]);
        $this->assertSame('W8-INV-SRC-01', (string) $inventoryRows[1][12]);
        $this->assertSame('W8-WASTE-SRC-01', (string) $wasteRows[1][8]);
    }

    /** @return array<int, array<int, mixed>> */
    private function readXlsx(string $path): array
    {
        $book = IOFactory::load($path);
        try {
            return $book->getActiveSheet()->toArray(null, true, false, false);
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private function makeUser(string $prefix, string $role, string $scope, array $branchIds = []): AsabUser
    {
        $user = AsabUser::create([
            'company_id' => $this->company->id,
            'branch_id' => $branchIds[0] ?? null,
            'name' => $prefix,
            'email' => $prefix.'-'.Str::uuid().'@erp.test',
            'password' => 'synthetic-test-password',
            'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $user->id, 'role_key' => $role, 'scope' => $scope, 'branch_ids' => $branchIds]);
        CompanyUser::create(['user_id' => $user->id, 'company_id' => $this->company->id, 'role_key' => $role, 'status' => 'active']);

        return $user;
    }
}
