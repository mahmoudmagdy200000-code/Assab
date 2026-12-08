<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Admin\Jobs\SendOwnerReportJob;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabRestaurant;
use Modules\Admin\Models\AsabSupplier;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Employee;
use Modules\Admin\Models\Operation;
use Modules\Admin\Models\ReportDefinition;
use Modules\Admin\Models\ReportDistribution;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\Inventory\Models\ConsumptionDailyCoverage;
use Modules\Inventory\Models\ConsumptionDailyLine;
use Modules\Inventory\Models\InventoryMonthlyCost;
use Modules\Purchase\Models\GoodsReceipt;
use Modules\Purchase\Models\PurchaseInvoice;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Models\ReturnOrder;
use Modules\Supplier\Models\Supplier;
use Tests\TestCase;

/**
 * T15 reports & distribution — the tasks shipped in this pass (T15.1, T15.5–T15.8,
 * T15.18). The ERP-upload P&L parse (T15.2) + manager table (T15.4) are deferred
 * pending the external ERP Excel schema, so they are not covered here.
 *
 * Run with: ./vendor/bin/pest tests/Feature/AsabReportsDistributionTest.php -d memory_limit=1024M
 */
class AsabReportsDistributionTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $company;

    private AsabBrand $brand;

    private AsabRestaurant $restA;

    private AsabRestaurant $restB;

    private Branch $branchA;

    private Branch $branchB;

    private AsabUser $admin;

    private AsabUser $accountant;

    private AsabUser $head;

    private AsabUser $branchUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = AsabCompany::create(['name' => 'Reports Co', 'plan' => 'Professional', 'status' => 'active']);
        $this->brand = AsabBrand::create(['company_id' => $this->company->id, 'name' => 'علامة', 'owner' => 'المالك', 'owner_email' => 'owner@rep.test', 'status' => 'active']);
        $this->restA = AsabRestaurant::create(['company_id' => $this->company->id, 'brand_id' => $this->brand->id, 'name' => 'مطعم أ', 'status' => 'active']);
        $this->restB = AsabRestaurant::create(['company_id' => $this->company->id, 'brand_id' => $this->brand->id, 'name' => 'مطعم ب', 'status' => 'active']);
        $this->branchA = Branch::factory()->create(['asab_company_id' => $this->company->id, 'asab_brand_id' => $this->brand->id, 'asab_restaurant_id' => $this->restA->id, 'name' => 'فرع أ']);
        $this->branchB = Branch::factory()->create(['asab_company_id' => $this->company->id, 'asab_brand_id' => $this->brand->id, 'asab_restaurant_id' => $this->restB->id, 'name' => 'فرع ب']);

        $this->admin = $this->user('admin@rep.test', 'admin');
        $this->accountant = $this->user('acc@rep.test', 'accountant');
        $this->head = $this->user('head@rep.test', 'head');
        $this->branchUser = $this->user('branch@rep.test', 'branch');
    }

    private function user(string $email, string $role, ?string $companyId = null): AsabUser
    {
        $targetCompanyId = $companyId ?? $this->company->id;
        $u = AsabUser::create(['company_id' => $targetCompanyId, 'name' => $role, 'email' => $email, 'password' => 'secret-password', 'status' => 'active']);
        AsabUserRole::create(['user_id' => $u->id, 'role_key' => $role, 'scope' => 'all']);
        CompanyUser::create([
            'company_id' => $targetCompanyId,
            'user_id' => $u->id,
            'role_key' => $role,
            'status' => 'active',
        ]);

        return $u;
    }

    private function op(string $module, int $amount, ?string $branchId = null, array $payload = [], array $attrs = []): Operation
    {
        return Operation::create(array_merge([
            'public_id' => strtoupper($module).'-'.Str::upper(Str::random(6)),
            'company_id' => $this->company->id,
            'branch_id' => $branchId ?? $this->branchA->id,
            'module_key' => $module,
            'payload' => $payload,
            'amount' => $amount,
            'match' => 'exact',
            'origin' => 'mobile',
            'status' => 'final-approved',
            'operation_date' => now(),
        ], $attrs));
    }

    // ---- T15.7 de-stub typed reports ----

    public function test_typed_reports_return_real_data_not_stubs(): void
    {
        $legacySupplier = Supplier::create([
            'name' => 'Legacy typed-report supplier',
            'email' => 'typed-'.Str::lower(Str::random(10)).'@report.test',
            'password' => 'secret-password',
            'status' => 'offline',
        ]);
        AsabSupplier::create([
            'company_id' => $this->company->id,
            'legacy_supplier_id' => $legacySupplier->id,
            'name' => 'مورد',
            'status' => 'active',
        ]);
        $manager = BranchManager::factory()->create(['branch_id' => $this->branchA->id]);
        $purchaseOrder = PurchaseOrder::factory()->create([
            'branch_id' => $this->branchA->id,
            'supplier_id' => $legacySupplier->id,
        ]);
        $goodsReceipt = GoodsReceipt::create([
            'receipt_number' => 'GR-'.Str::upper(Str::random(8)),
            'purchase_order_id' => $purchaseOrder->id,
            'branch_id' => $this->branchA->id,
            'received_by' => $manager->id,
            'status' => 'completed',
            'total_items_expected' => 1,
            'total_items_received' => 1,
            'expected_amount' => 30.00,
            'received_amount' => 30.00,
        ]);
        $invoice = PurchaseInvoice::create([
            'invoice_number' => 'INV-'.Str::upper(Str::random(8)),
            'goods_receipt_id' => $goodsReceipt->id,
            'purchase_order_id' => $purchaseOrder->id,
            'supplier_id' => $legacySupplier->id,
            'invoice_date' => today()->toDateString(),
            'due_date' => today()->addDays(30)->toDateString(),
            'amount_before_tax' => 26.09,
            'tax_rate' => 15.00,
            'tax_amount' => 3.91,
            'total_amount' => 30.00,
            'final_amount' => 30.00,
            'status' => 'pending',
        ]);
        $this->op('purchases', 3000, $this->branchA->id, [
            'supplierId' => $legacySupplier->id,
            'invoiceId' => $invoice->id,
        ], ['source_module' => 'purchase', 'source_id' => $purchaseOrder->id]);
        $this->op('sales', 800, null, ['items' => [['name' => 'برجر', 'qty' => 2, 'revenue' => 500]]]);
        $this->op('sales', 10000);
        $this->op('expenses', 4000);

        $sup = $this->actingAs($this->accountant, 'sanctum')->postJson('/api/v1/reports/supplier-performance', []);
        $sup->assertOk();
        $this->assertNotEmpty($sup->json('data.suppliers'));
        $this->assertSame('Net Value of Approved Invoices', $sup->json('data.metricName'));
        $this->assertSame(3000, $sup->json('data.suppliers.0.totalHalalas'));
        $this->assertSame('مورد', $sup->json('data.suppliers.0.supplierName'));

        $menu = $this->actingAs($this->accountant, 'sanctum')->postJson('/api/v1/reports/menu-engineering', []);
        $menu->assertOk();
        $this->assertNotEmpty($menu->json('data.items'));
        $this->assertSame('برجر', $menu->json('data.items.0.name'));

        $be = $this->actingAs($this->accountant, 'sanctum')->postJson('/api/v1/reports/breakeven', []);
        $be->assertOk();
        $this->assertArrayHasKey('breakevenRevenue', $be->json('data'));
        $this->assertArrayHasKey('contributionMarginPct', $be->json('data'));
    }

    public function test_supplier_performance_uses_final_approved_invoices_and_approved_returns_once(): void
    {
        $legacySupplier = Supplier::create([
            'name' => 'Legacy supplier',
            'email' => 'legacy-'.Str::lower(Str::random(10)).'@report.test',
            'password' => 'secret-password',
            'status' => 'offline',
        ]);
        $supplier = AsabSupplier::create([
            'company_id' => $this->company->id,
            'legacy_supplier_id' => $legacySupplier->id,
            'name' => 'Approved supplier',
            'status' => 'active',
        ]);

        $manager = BranchManager::factory()->create(['branch_id' => $this->branchA->id]);
        $purchaseOrder = PurchaseOrder::factory()->create([
            'branch_id' => $this->branchA->id,
            'supplier_id' => $legacySupplier->id,
        ]);
        $goodsReceipt = GoodsReceipt::create([
            'receipt_number' => 'GR-'.Str::upper(Str::random(8)),
            'purchase_order_id' => $purchaseOrder->id,
            'branch_id' => $this->branchA->id,
            'received_by' => $manager->id,
            'status' => 'completed',
            'total_items_expected' => 1,
            'total_items_received' => 1,
            'expected_amount' => 100.00,
            'received_amount' => 100.00,
        ]);
        $invoice = PurchaseInvoice::create([
            'invoice_number' => 'INV-'.Str::upper(Str::random(8)),
            'goods_receipt_id' => $goodsReceipt->id,
            'purchase_order_id' => $purchaseOrder->id,
            'supplier_id' => $legacySupplier->id,
            'invoice_date' => today()->toDateString(),
            'due_date' => today()->addDays(30)->toDateString(),
            'amount_before_tax' => 86.96,
            'tax_rate' => 15.00,
            'tax_amount' => 13.04,
            'total_amount' => 100.00,
            'final_amount' => 100.00,
            'status' => 'pending',
        ]);
        $secondReceipt = GoodsReceipt::create([
            'receipt_number' => 'GR-'.Str::upper(Str::random(8)),
            'purchase_order_id' => $purchaseOrder->id,
            'branch_id' => $this->branchA->id,
            'received_by' => $manager->id,
            'status' => 'completed',
            'total_items_expected' => 1,
            'total_items_received' => 1,
            'expected_amount' => 20.00,
            'received_amount' => 20.00,
        ]);
        $secondInvoice = PurchaseInvoice::create([
            'invoice_number' => 'INV-'.Str::upper(Str::random(8)),
            'goods_receipt_id' => $secondReceipt->id,
            'purchase_order_id' => $purchaseOrder->id,
            'supplier_id' => $legacySupplier->id,
            'invoice_date' => today()->toDateString(),
            'due_date' => today()->addDays(30)->toDateString(),
            'amount_before_tax' => 17.39,
            'tax_rate' => 15.00,
            'tax_amount' => 2.61,
            'total_amount' => 20.00,
            'final_amount' => 20.00,
            'status' => 'pending',
        ]);
        $returnOrder = ReturnOrder::create([
            'return_number' => 'RET-'.Str::upper(Str::random(8)),
            'purchase_order_id' => $purchaseOrder->id,
            'supplier_id' => $legacySupplier->id,
            'branch_id' => $this->branchA->id,
            'created_by' => $manager->id,
            'return_date' => now()->toDateString(),
            'status' => 'approved',
            'required_action' => 'cash_refund',
            'total_return_amount' => 15.00,
            'financial_status' => 'approved_by_head',
        ]);
        $unapprovedReturn = ReturnOrder::create([
            'return_number' => 'RET-'.Str::upper(Str::random(8)),
            'purchase_order_id' => $purchaseOrder->id,
            'supplier_id' => $legacySupplier->id,
            'branch_id' => $this->branchA->id,
            'created_by' => $manager->id,
            'return_date' => now()->toDateString(),
            'status' => 'approved',
            'required_action' => 'cash_refund',
            'total_return_amount' => 99.00,
            'financial_status' => 'reviewed_by_accountant',
        ]);
        $noInvoiceOrder = PurchaseOrder::factory()->create([
            'branch_id' => $this->branchA->id,
            'supplier_id' => $legacySupplier->id,
        ]);

        $financialReview = [
            'evidence' => [
                ['receiptId' => $goodsReceipt->id, 'invoiceId' => $invoice->id, 'invoiceRevision' => 0, 'priceDecisionIds' => []],
                ['receiptId' => $secondReceipt->id, 'invoiceId' => $secondInvoice->id, 'invoiceRevision' => 0, 'priceDecisionIds' => []],
            ],
            'netHalalas' => 10435,
            'taxHalalas' => 1565,
            'payableHalalas' => 12000,
        ];
        $this->op('purchases', 12000, $this->branchA->id, [
            'supplierId' => $legacySupplier->id,
            'invoiceId' => $secondInvoice->id,
            'purchaseFinancialReview' => $financialReview,
        ], ['source_module' => 'purchase', 'source_id' => $purchaseOrder->id]);
        $this->op('purchases', 12000, $this->branchA->id, [
            'supplierId' => $legacySupplier->id,
            'invoiceId' => $secondInvoice->id,
            'purchaseFinancialReview' => $financialReview,
        ], ['source_module' => 'purchase', 'source_id' => $purchaseOrder->id]);
        $this->op('purchases', 40000, $this->branchA->id, [
            'supplierId' => $legacySupplier->id,
            'invoiceId' => (string) Str::uuid(),
        ], ['source_module' => 'purchase', 'source_id' => $purchaseOrder->id]);
        $this->op('purchases', 90000, $this->branchA->id, [
            'supplierId' => $legacySupplier->id,
            'invoiceId' => (string) Str::uuid(),
        ], ['source_module' => 'purchase', 'source_id' => $noInvoiceOrder->id]);
        $this->op('purchases', 50000, $this->branchA->id, [
            'supplierId' => $legacySupplier->id,
        ], ['source_module' => 'purchase', 'source_id' => (string) Str::uuid(), 'status' => 'pending']);
        $this->op('purchases', 30000, $this->branchA->id, [
            'supplierId' => $legacySupplier->id,
        ], ['source_module' => 'purchase', 'source_id' => (string) Str::uuid(), 'status' => 'approved']);
        $this->op('purchases', 20000, $this->branchA->id, [
            'supplierId' => $legacySupplier->id,
        ], ['source_module' => 'purchase', 'source_id' => (string) Str::uuid(), 'status' => 'rejected']);
        $this->op('purchases', 45000, $this->branchA->id, [
            'supplierId' => $legacySupplier->id,
        ], ['source_module' => 'purchase_price_decision', 'source_id' => (string) Str::uuid()]);
        $this->op('purchases', -1500, $this->branchA->id, [
            'returnOrderId' => $returnOrder->id,
        ], ['source_module' => 'purchase_return', 'source_id' => $returnOrder->id]);
        $this->op('purchases', -1500, $this->branchA->id, [
            'returnOrderId' => $returnOrder->id,
        ], ['source_module' => 'purchase_return', 'source_id' => $returnOrder->id]);
        $this->op('purchases', -9900, $this->branchA->id, [
            'returnOrderId' => $unapprovedReturn->id,
        ], ['source_module' => 'purchase_return', 'source_id' => $unapprovedReturn->id]);
        $this->op('purchases', 70000, $this->branchB->id, [
            'supplierId' => $legacySupplier->id,
            'invoiceId' => (string) Str::uuid(),
        ], ['source_module' => 'purchase', 'source_id' => (string) Str::uuid()]);
        $this->op('purchases', 60000, $this->branchA->id, [
            'supplierId' => $legacySupplier->id,
        ], [
            'source_module' => 'purchase',
            'source_id' => (string) Str::uuid(),
            'status' => 'pending',
            'operation_date' => now()->subMonths(2),
        ]);

        $otherCompany = AsabCompany::create(['name' => 'Other reports tenant', 'plan' => 'Professional', 'status' => 'active']);
        $otherBranch = Branch::factory()->create(['asab_company_id' => $otherCompany->id]);
        $this->op('purchases', 70000, $otherBranch->id, [
            'supplierId' => $legacySupplier->id,
        ], [
            'company_id' => $otherCompany->id,
            'source_module' => 'purchase',
            'source_id' => (string) Str::uuid(),
            'status' => 'pending',
        ]);

        $response = $this->actingAs($this->accountant, 'sanctum')->postJson('/api/v1/reports/supplier-performance', [
            'from' => now()->startOfMonth()->toDateString(),
            'to' => now()->endOfMonth()->toDateString(),
            'branchIds' => [$this->branchA->id],
        ]);

        $response->assertOk();
        $this->assertSame('Net Value of Approved Invoices', $response->json('data.metricName'));
        $row = collect($response->json('data.suppliers'))->firstWhere('supplierId', $legacySupplier->id);
        $this->assertNotNull($row);
        $this->assertSame('Approved supplier', $row['supplierName']);
        $this->assertSame(2, $row['invoiceCount']);
        $this->assertSame(5, $row['orderCount']);
        $this->assertSame(10500, $row['netValueOfApprovedInvoicesHalalas']);
        $this->assertSame(10500, $row['totalHalalas']);
        $this->assertSame(1, $row['pendingOrderCount']);
        $this->assertSame(50000, $row['pendingOrderValueHalalas']);
        $this->assertSame(1, $row['awaitingFinalApprovalOrderCount']);
        $this->assertSame(30000, $row['awaitingFinalApprovalOrderValueHalalas']);
        $this->assertSame(1, $row['rejectedOrderCount']);
        $this->assertSame(20000, $row['rejectedOrderValueHalalas']);

        $tenantScope = $this->actingAs($this->accountant, 'sanctum')->postJson('/api/v1/reports/supplier-performance', [
            'from' => now()->startOfMonth()->toDateString(),
            'to' => now()->endOfMonth()->toDateString(),
        ]);
        $tenantScope->assertOk();
        $tenantRow = collect($tenantScope->json('data.suppliers'))->firstWhere('supplierId', $legacySupplier->id);
        $this->assertNotNull($tenantRow);
        $this->assertSame(1, $tenantRow['pendingOrderCount']);
        $this->assertSame(50000, $tenantRow['pendingOrderValueHalalas']);
    }

    public function test_supplier_performance_reports_the_live_status_after_a_rejected_order_is_resubmitted(): void
    {
        $legacySupplier = Supplier::create([
            'name' => 'Resubmission supplier',
            'email' => 'resub-'.Str::lower(Str::random(10)).'@report.test',
            'password' => 'secret-password',
            'status' => 'offline',
        ]);
        AsabSupplier::create([
            'company_id' => $this->company->id,
            'legacy_supplier_id' => $legacySupplier->id,
            'name' => 'Resubmission supplier',
            'status' => 'active',
        ]);
        $purchaseOrder = PurchaseOrder::factory()->create([
            'branch_id' => $this->branchA->id,
            'supplier_id' => $legacySupplier->id,
        ]);

        $rejectedAttempt = $this->op('purchases', 30000, $this->branchA->id, [
            'supplierId' => $legacySupplier->id,
        ], [
            'source_module' => 'purchase',
            'source_id' => $purchaseOrder->id,
            'status' => Operation::STATUS_REJECTED,
        ]);
        $this->op('purchases', 40000, $this->branchA->id, [
            'supplierId' => $legacySupplier->id,
            'supersedesOperationId' => $rejectedAttempt->id,
        ], [
            'source_module' => 'purchase',
            'source_id' => $purchaseOrder->id,
            'status' => Operation::STATUS_PENDING,
        ]);

        $response = $this->actingAs($this->accountant, 'sanctum')->postJson('/api/v1/reports/supplier-performance', [
            'from' => now()->startOfMonth()->toDateString(),
            'to' => now()->endOfMonth()->toDateString(),
            'branchIds' => [$this->branchA->id],
        ]);

        $response->assertOk();
        $row = collect($response->json('data.suppliers'))->firstWhere('supplierId', $legacySupplier->id);
        $this->assertNotNull($row);
        $this->assertSame(1, $row['orderCount']);
        $this->assertSame(1, $row['pendingOrderCount']);
        $this->assertSame(40000, $row['pendingOrderValueHalalas']);
        $this->assertSame(0, $row['rejectedOrderCount']);
        $this->assertSame(0, $row['rejectedOrderValueHalalas']);
    }

    public function test_payroll_honors_branch_filter(): void
    {
        Employee::create(['company_id' => $this->company->id, 'branch_id' => $this->branchA->id, 'emp_number' => 'E-A1', 'name' => 'أ1', 'role' => 'cashier', 'monthly_salary' => 1000, 'status' => 'active', 'hire_date' => '2020-01-01']);
        Employee::create(['company_id' => $this->company->id, 'branch_id' => $this->branchA->id, 'emp_number' => 'E-A2', 'name' => 'أ2', 'role' => 'cashier', 'monthly_salary' => 1000, 'status' => 'active', 'hire_date' => '2020-01-01']);
        Employee::create(['company_id' => $this->company->id, 'branch_id' => $this->branchB->id, 'emp_number' => 'E-B1', 'name' => 'ب1', 'role' => 'cashier', 'monthly_salary' => 5000, 'status' => 'active', 'hire_date' => '2020-01-01']);

        $res = $this->actingAs($this->accountant, 'sanctum')->postJson('/api/v1/reports/payroll', ['branchIds' => [$this->branchA->id]]);
        $res->assertOk()->assertJsonPath('data.totalPayroll', 2000)->assertJsonPath('data.headcount', 2);
    }

    public function test_typed_reports_are_role_gated(): void
    {
        $this->actingAs($this->branchUser, 'sanctum')->postJson('/api/v1/reports/profit-loss', [])->assertStatus(403);
        $this->actingAs($this->branchUser, 'sanctum')->postJson('/api/v1/reports/supplier-performance', [])->assertStatus(403);
    }

    public function test_supplier_performance_respects_assigned_branch_scope_for_default_and_explicit_requests(): void
    {
        $supplier = AsabSupplier::create([
            'company_id' => $this->company->id,
            'name' => 'Scoped supplier',
            'status' => 'active',
        ]);
        $scopedAccountant = $this->user('scoped-acc@rep.test', 'accountant');
        AsabUserRole::query()->where('user_id', $scopedAccountant->id)->firstOrFail()->update([
            'scope' => 'branch',
            'branch_ids' => [$this->branchA->id],
        ]);

        $this->op('purchases', 1000, $this->branchA->id, [
            'supplierId' => $supplier->id,
        ], [
            'source_module' => 'purchase',
            'source_id' => (string) Str::uuid(),
        ]);
        $this->op('purchases', 5000, $this->branchB->id, [
            'supplierId' => $supplier->id,
        ], [
            'source_module' => 'purchase',
            'source_id' => (string) Str::uuid(),
        ]);

        $defaultScope = $this->actingAs($scopedAccountant, 'sanctum')
            ->postJson('/api/v1/reports/supplier-performance', []);
        $defaultScope->assertOk();
        $this->assertSame(1, $defaultScope->json('data.suppliers.0.orderCount'));
        $this->assertCount(1, $defaultScope->json('data.suppliers'));

        $requestedOutsideScope = $this->actingAs($scopedAccountant, 'sanctum')
            ->postJson('/api/v1/reports/supplier-performance', ['branchIds' => [$this->branchB->id]]);
        $requestedOutsideScope->assertOk();
        $this->assertSame([], $requestedOutsideScope->json('data.suppliers'));
    }

    // ---- T15.6 generate scope + download ----

    public function test_generate_honors_restaurant_scope(): void
    {
        $this->op('sales', 1000, $this->branchA->id);
        $this->op('sales', 5000, $this->branchB->id);

        $res = $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/admin/reports/generate', [
            'reportKey' => 'pl',
            'restaurantIds' => [$this->restA->id],
        ]);
        $res->assertOk()->assertJsonPath('data.income', 1000); // only restaurant A's branch
    }

    public function test_generate_pdf_streams_binary(): void
    {
        $this->op('sales', 1000, $this->branchA->id);

        $res = $this->actingAs($this->admin, 'sanctum')->post('/api/v1/admin/reports/generate', [
            'reportKey' => 'pl',
            'format' => 'pdf',
        ]);
        $res->assertOk();
        $this->assertStringContainsString('application/pdf', $res->headers->get('content-type'));
    }

    // ---- T15.8 builder saved list + run ----

    public function test_builder_save_list_run_roundtrip(): void
    {
        $this->op('sales', 1000);

        $definition = ['dimensions' => ['moduleKey'], 'metrics' => ['totalAmount']];
        $saved = $this->actingAs($this->accountant, 'sanctum')->postJson('/api/v1/reports/builder/save', [
            'name' => 'مبيعاتي', 'definition' => $definition,
        ]);
        $saved->assertCreated();
        $id = $saved->json('id');

        $list = $this->actingAs($this->accountant, 'sanctum')->getJson('/api/v1/reports/builder/saved');
        $list->assertOk();
        $this->assertTrue(collect($list->json('data'))->pluck('id')->contains($id));

        $run = $this->actingAs($this->accountant, 'sanctum')->postJson('/api/v1/reports/builder/'.$id.'/run');
        $run->assertOk()->assertJsonStructure(['rows', 'totals', 'rowCount']);
    }

    public function test_builder_unknown_dimension_is_422(): void
    {
        $this->actingAs($this->accountant, 'sanctum')->postJson('/api/v1/reports/builder/preview', [
            'dimensions' => ['bogusField'],
        ])->assertStatus(422);
    }

    public function test_builder_run_foreign_tenant_is_404(): void
    {
        $otherCompany = AsabCompany::create(['name' => 'Other', 'plan' => 'Professional', 'status' => 'active']);
        $otherAcc = $this->user('acc@other.test', 'accountant', $otherCompany->id);
        $foreignDef = ReportDefinition::create([
            'company_id' => $otherCompany->id, 'created_by_id' => $otherAcc->id,
            'name' => 'أجنبي', 'definition' => ['metrics' => ['count']],
        ]);

        $this->actingAs($this->accountant, 'sanctum')->postJson('/api/v1/reports/builder/'.$foreignDef->id.'/run')
            ->assertStatus(404);
    }

    public function test_builder_preview_is_tenant_isolated(): void
    {
        $this->op('sales', 1000);
        $otherCompany = AsabCompany::create(['name' => 'Leak Co', 'plan' => 'Professional', 'status' => 'active']);
        Operation::create([
            'public_id' => 'SALES-LEAK', 'company_id' => $otherCompany->id, 'branch_id' => $this->branchB->id,
            'module_key' => 'sales', 'payload' => [], 'amount' => 9999, 'status' => 'final-approved', 'operation_date' => now(),
        ]);

        $res = $this->actingAs($this->accountant, 'sanctum')->postJson('/api/v1/reports/builder/preview', [
            'metrics' => ['totalAmount'],
        ]);
        $res->assertOk();
        $this->assertSame(1000, $res->json('totals.totalAmount')); // excludes the other company's 9999
    }

    // ---- T15.1 upload verification ----

    public function test_upload_verifies_valid_sheet_and_fails_empty(): void
    {
        Storage::fake('public');

        $ok = $this->actingAs($this->admin, 'sanctum')->post('/api/v1/admin/reports/pl/upload', [
            'file' => UploadedFile::fake()->createWithContent('pl.csv', "label,value\nالإيرادات,1000\nالمصروفات,400\n"),
        ]);
        $ok->assertOk()->assertJsonPath('status', 'verified');
        $this->assertSame(2, $ok->json('rowCount'));

        $bad = $this->actingAs($this->admin, 'sanctum')->post('/api/v1/admin/reports/pl/upload', [
            'file' => UploadedFile::fake()->createWithContent('empty.csv', "onlyheader\n"),
        ]);
        $bad->assertOk()->assertJsonPath('status', 'failed');
        $this->assertNotEmpty($bad->json('errors'));

        $wrong = $this->actingAs($this->admin, 'sanctum')->post('/api/v1/admin/reports/pl/upload', [
            'file' => UploadedFile::fake()->create('bad.txt', 4),
        ]);
        $wrong->assertStatus(422);
    }

    // ---- T15.5 mark distribution viewed ----

    public function test_mark_distribution_viewed(): void
    {
        $dist = ReportDistribution::create([
            'company_id' => $this->company->id, 'report_key' => 'pl', 'restaurant_id' => $this->restA->id,
            'channels' => ['inApp'], 'period_from' => '2026-07-01', 'period_to' => '2026-07-31',
            'sent' => true, 'sent_at' => now(),
        ]);

        $this->actingAs($this->accountant, 'sanctum')->postJson('/api/v1/company/me/reports/distributions/'.$dist->id.'/viewed')
            ->assertOk()->assertJsonPath('viewed', true);

        $this->assertTrue((bool) $dist->fresh()->viewed);
        $this->assertNotNull($dist->fresh()->viewed_at);
    }

    public function test_mark_distribution_viewed_foreign_tenant_is_404(): void
    {
        $otherCompany = AsabCompany::create(['name' => 'Other', 'plan' => 'Professional', 'status' => 'active']);
        $dist = ReportDistribution::create([
            'company_id' => $otherCompany->id, 'report_key' => 'pl', 'restaurant_id' => $this->restA->id,
            'channels' => ['inApp'], 'sent' => true, 'sent_at' => now(),
        ]);

        $this->actingAs($this->accountant, 'sanctum')->postJson('/api/v1/company/me/reports/distributions/'.$dist->id.'/viewed')
            ->assertStatus(404);
    }

    // ---- T15.3 owner dispatch ----

    public function test_send_queues_owner_email_and_notifies_owner_in_app(): void
    {
        Queue::fake();
        $owner = $this->user('owneruser@rep.test', 'company-admin');
        $this->brand->update(['owner_user_id' => $owner->id, 'owner_email' => 'owner@rep.test']);
        $this->op('sales', 1000, $this->branchA->id);

        $res = $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/admin/reports/pl/send', [
            'period' => ['from' => '2026-07-01', 'to' => '2026-07-31'],
            'restaurantIds' => [$this->restA->id],
            'method' => 'both',
            'format' => 'pdf',
            'coverMessage' => 'تفضلوا التقرير الشهري',
        ]);
        $res->assertOk()->assertJsonPath('sentCount', 1);

        Queue::assertPushed(SendOwnerReportJob::class, 1); // email queued to the owner
        $this->assertDatabaseHas('asab_notifications', ['user_id' => $owner->id, 'type' => 'report.received']);
        $this->assertDatabaseHas('asab_report_distributions', [
            'report_key' => 'pl', 'restaurant_id' => $this->restA->id, 'sent' => 1, 'cover_message' => 'تفضلوا التقرير الشهري',
        ]);
    }

    public function test_send_without_restaurant_ids_targets_all_active(): void
    {
        Queue::fake();
        $res = $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/admin/reports/pl/send', [
            'period' => ['from' => '2026-07-01', 'to' => '2026-07-31'],
            'method' => 'inApp',
        ]);
        $res->assertOk()->assertJsonPath('sentCount', 2); // restA + restB, both active
    }

    public function test_report_service_scopes_by_company_id_without_tenant_context(): void
    {
        // Simulates the queued-job context: no HTTP request → Operation's tenant
        // global scope is inert. Without an explicit companyId the P&L would sum
        // every company's operations (the confirmed cross-tenant leak).
        $this->op('sales', 1000, $this->branchA->id);
        $otherCompany = AsabCompany::create(['name' => 'Other Co', 'plan' => 'Professional', 'status' => 'active']);
        Operation::create([
            'public_id' => 'SALES-OTHER', 'company_id' => $otherCompany->id, 'branch_id' => $this->branchB->id,
            'module_key' => 'sales', 'payload' => [], 'amount' => 9999, 'status' => 'final-approved', 'operation_date' => now(),
        ]);

        $reports = app(\Modules\Admin\Services\ReportService::class);
        $scoped = $reports->build(['companyId' => $this->company->id, 'reportKey' => 'pl', 'period' => ['from' => null, 'to' => null], 'branchIds' => null]);
        $this->assertSame(1000, $scoped['data']['income']); // only company A — never the other tenant's 9999
    }

    public function test_platform_admin_bulk_send_without_restaurants_is_422(): void
    {
        $platformAdmin = AsabUser::create(['company_id' => null, 'name' => 'root', 'email' => 'root@asab.test', 'password' => 'secret-password', 'status' => 'active']);
        AsabUserRole::create(['user_id' => $platformAdmin->id, 'role_key' => 'admin', 'scope' => 'all']);

        $this->actingAs($platformAdmin, 'sanctum')->postJson('/api/v1/admin/reports/pl/send', [
            'period' => ['from' => '2026-07-01', 'to' => '2026-07-31'],
            'method' => 'inApp',
        ])->assertStatus(422);
    }

    public function test_send_is_idempotent_per_restaurant_period(): void
    {
        Queue::fake();
        $payload = ['period' => ['from' => '2026-07-01', 'to' => '2026-07-31'], 'restaurantIds' => [$this->restA->id], 'method' => 'inApp'];
        $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/admin/reports/pl/send', $payload)->assertOk();
        $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/admin/reports/pl/send', $payload)->assertOk();

        $this->assertSame(1, ReportDistribution::where('report_key', 'pl')->where('restaurant_id', $this->restA->id)->count());
    }

    // ---- T15.18 HEAD-7 financial cards ----

    public function test_profit_loss_uses_confirmed_consumption_and_final_operations(): void
    {
        $this->op('sales', 800, $this->branchA->id, [], ['operation_date' => '2026-07-15 12:00:00', 'status' => Operation::STATUS_FINAL]);
        $this->op('sales', 150, $this->branchA->id, [], ['operation_date' => '2026-07-15 12:00:00', 'status' => Operation::STATUS_APPROVED]);
        $this->op('sales', 200, $this->branchA->id, [], ['operation_date' => '2026-07-15 12:00:00', 'status' => Operation::STATUS_PENDING]);
        $this->op('sales', 50, $this->branchA->id, [], ['operation_date' => '2026-07-15 12:00:00', 'status' => Operation::STATUS_REJECTED]);
        $this->op('sales', 500, $this->branchB->id, [], ['operation_date' => '2026-07-15 12:00:00', 'status' => Operation::STATUS_FINAL]);
        $this->op('purchases', 300, $this->branchA->id, [], ['operation_date' => '2026-07-15 12:00:00']);
        $this->op('expenses', 100, $this->branchA->id, [], ['operation_date' => '2026-07-15 12:00:00', 'status' => Operation::STATUS_FINAL]);
        $this->confirmedConsumption('2026-07-15', $this->branchA->id, 2, 50);
        $this->confirmedConsumption('2026-07-16', $this->branchA->id, 0, 50);

        $res = $this->actingAs($this->accountant, 'sanctum')->postJson('/api/v1/reports/profit-loss', [
            'from' => '2026-07-15', 'to' => '2026-07-16', 'branchIds' => [$this->branchA->id],
        ]);

        $res->assertOk()
            ->assertJsonPath('data.income', 800)
            ->assertJsonPath('data.costOfGoodsSold', 100)
            ->assertJsonPath('data.grossProfit', 700)
            ->assertJsonPath('data.netProfit', 600)
            ->assertJsonPath('data.costOfGoodsSoldStatus', 'available');
    }

    public function test_profit_loss_reports_partial_consumption_as_unavailable(): void
    {
        $this->op('sales', 800, $this->branchA->id, [], ['operation_date' => '2026-07-15', 'status' => Operation::STATUS_FINAL]);
        $this->confirmedConsumption('2026-07-15', $this->branchA->id, 2, 50, 'PARTIAL');

        $res = $this->actingAs($this->accountant, 'sanctum')->postJson('/api/v1/reports/profit-loss', [
            'from' => '2026-07-15', 'to' => '2026-07-15', 'branchIds' => [$this->branchA->id],
        ]);

        $res->assertOk()
            ->assertJsonPath('data.costOfGoodsSold', null)
            ->assertJsonPath('data.grossProfit', null)
            ->assertJsonPath('data.netProfit', null)
            ->assertJsonPath('data.costOfGoodsSoldStatus', 'unavailable');
    }

    public function test_profit_loss_uses_confirmed_consumption_instead_of_purchase_spend(): void
    {
        $this->op('sales', 800, $this->branchA->id, [], ['operation_date' => '2026-07-15 12:00:00', 'status' => Operation::STATUS_FINAL]);
        $this->op('purchases', 300, $this->branchA->id, [], ['operation_date' => '2026-07-15 12:00:00']);
        $this->op('expenses', 100, $this->branchA->id, [], ['operation_date' => '2026-07-15 12:00:00', 'status' => Operation::STATUS_FINAL]);
        $this->confirmedConsumption('2026-07-15', $this->branchA->id, 2, 50);
        $this->confirmedConsumption('2026-07-16', $this->branchA->id, 0, 50);

        $res = $this->actingAs($this->accountant, 'sanctum')->postJson('/api/v1/reports/profit-loss', [
            'from' => '2026-07-15', 'to' => '2026-07-16', 'branchIds' => [$this->branchA->id],
        ]);

        $res->assertOk()
            ->assertJsonPath('data.income', 800)
            ->assertJsonPath('data.purchases', 300)
            ->assertJsonPath('data.costOfGoodsSold', 100)
            ->assertJsonPath('data.netProfit', 600);
    }

    public function test_profit_loss_includes_the_entire_end_date(): void
    {
        $this->op('sales', 800, $this->branchA->id, [], ['operation_date' => '2026-07-15 12:30:00', 'status' => Operation::STATUS_FINAL]);

        $res = $this->actingAs($this->accountant, 'sanctum')->postJson('/api/v1/reports/profit-loss', [
            'from' => '2026-07-15', 'to' => '2026-07-15', 'branchIds' => [$this->branchA->id],
        ]);

        $res->assertOk()->assertJsonPath('data.income', 800);

        $summary = $this->actingAs($this->accountant, 'sanctum')->postJson('/api/v1/reports/sales-summary', [
            'from' => '2026-07-15', 'to' => '2026-07-15', 'branchIds' => [$this->branchA->id],
        ]);
        $summary->assertOk()->assertJsonPath('data.totalSales', 800);
    }

    public function test_confirmed_zero_consumption_is_distinct_from_missing_consumption(): void
    {
        $this->op('sales', 1000, $this->branchA->id, [], ['operation_date' => '2026-07-15 12:00:00', 'status' => Operation::STATUS_FINAL]);
        $this->confirmedConsumption('2026-07-15', $this->branchA->id, 0, 50);
        $this->confirmedConsumption('2026-07-16', $this->branchA->id, 0, 50);

        $res = $this->actingAs($this->accountant, 'sanctum')->postJson('/api/v1/reports/profit-loss', [
            'from' => '2026-07-15', 'to' => '2026-07-16', 'branchIds' => [$this->branchA->id],
        ]);

        $res->assertOk()
            ->assertJsonPath('data.costOfGoodsSold', 0)
            ->assertJsonPath('data.costOfGoodsSoldStatus', 'available')
            ->assertJsonPath('data.netProfit', 1000);
    }

    public function test_profit_loss_cannot_widen_a_branch_scoped_accountant(): void
    {
        $accountant = $this->user('branch-scoped@rep.test', 'accountant');
        AsabUserRole::where('user_id', $accountant->id)->firstOrFail()->update([
            'scope' => 'branch',
            'branch_ids' => [$this->branchA->id],
        ]);
        $this->op('sales', 800, $this->branchA->id, [], ['operation_date' => '2026-07-15 12:00:00', 'status' => Operation::STATUS_FINAL]);
        $this->op('sales', 500, $this->branchB->id, [], ['operation_date' => '2026-07-15 12:00:00', 'status' => Operation::STATUS_FINAL]);

        $res = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/reports/profit-loss', [
            'from' => '2026-07-15', 'to' => '2026-07-15', 'branchIds' => [$this->branchB->id],
        ]);

        $res->assertOk()
            ->assertJsonPath('data.income', 0)
            ->assertJsonPath('data.costOfGoodsSold', null)
            ->assertJsonPath('data.costOfGoodsSoldStatus', 'unavailable');

        $breakEven = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/reports/breakeven', [
            'from' => '2026-07-15', 'to' => '2026-07-15', 'branchIds' => [$this->branchB->id],
        ]);
        $breakEven->assertOk()->assertJsonPath('data.revenue', 0);
    }

    public function test_profit_loss_resolves_brand_scope_through_restaurant_branches(): void
    {
        $restaurantLinkedBranch = Branch::factory()->create([
            'asab_company_id' => $this->company->id,
            'asab_brand_id' => null,
            'asab_restaurant_id' => $this->restA->id,
            'name' => 'فرع مرتبط بالمطعم فقط',
        ]);
        $accountant = $this->user('brand-scoped@rep.test', 'accountant');
        AsabUserRole::where('user_id', $accountant->id)->firstOrFail()->update([
            'scope' => 'brand',
            'brand_ids' => [$this->brand->id],
            'restaurant_ids' => [],
        ]);
        $this->op('sales', 800, $this->branchA->id, [], ['operation_date' => '2026-07-15 12:00:00', 'status' => Operation::STATUS_FINAL]);
        $this->op('sales', 500, $restaurantLinkedBranch->id, [], ['operation_date' => '2026-07-15 12:00:00', 'status' => Operation::STATUS_FINAL]);

        $res = $this->actingAs($accountant, 'sanctum')->postJson('/api/v1/reports/profit-loss', [
            'from' => '2026-07-15', 'to' => '2026-07-15',
        ]);

        $res->assertOk()->assertJsonPath('data.income', 1300);
    }

    public function test_head_owner_report_applies_its_month_to_every_financial_metric(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-07-15 12:00:00');
        try {
            $this->op('sales', 400, $this->branchA->id, [], ['erp_posted' => true, 'erp_posted_at' => '2026-06-30 23:59:59']);
            $this->op('sales', 800, $this->branchA->id, [], ['erp_posted' => true, 'erp_posted_at' => '2026-07-01 00:00:00']);

            $res = $this->actingAs($this->head, 'sanctum')->getJson('/api/v1/head/reports/owner');

            $res->assertOk()
                ->assertJsonPath('headline.salesPosted', 800)
                ->assertJsonPath('headline.currentMonthNet', 800)
                ->assertJsonPath('categoryBreakdown.0.amount', 800);
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    private function confirmedConsumption(string $date, string $branchId, float $quantity, int $unitCostHalalas, string $dayStatus = 'COMPLETE'): void
    {
        $itemId = (string) Str::uuid();
        $coverage = ConsumptionDailyCoverage::create([
            'company_id' => $this->company->id,
            'source_system' => 'external_pos',
            'branch_id' => $branchId,
            'branch_code' => $branchId,
            'business_date' => $date,
            'revision' => 1,
            'day_status' => $dayStatus,
            'includes_waste' => false,
            'content_hash' => hash('sha256', $date.$itemId),
            'status' => 'CONFIRMED',
            'batch_id' => (string) Str::uuid(),
            'confirmed_by_id' => $this->accountant->id,
            'confirmed_at' => now(),
        ]);

        ConsumptionDailyLine::create([
            'coverage_id' => $coverage->id,
            'company_id' => $this->company->id,
            'branch_id' => $branchId,
            'business_date' => $date,
            'item_id' => $itemId,
            'item_code' => 'ITEM-1',
            'unit_code' => 'kg',
            'consumed_qty' => $quantity,
            'included_waste_qty' => 0,
            'normal_consumed_qty' => $quantity,
        ]);

        InventoryMonthlyCost::create([
            'company_id' => $this->company->id,
            'branch_id' => $branchId,
            'item_id' => $itemId,
            'year_month' => substr($date, 0, 7),
            'opening_qty' => 0,
            'opening_value_halalas' => 0,
            'purchases_qty' => 1,
            'purchases_value_halalas' => $unitCostHalalas,
            'transfers_in_qty' => 0,
            'transfers_in_value_halalas' => 0,
            'unit_cost_halalas' => $unitCostHalalas,
            'status' => InventoryMonthlyCost::STATUS_APPROVED,
            'revision' => 1,
            'approved_by_id' => $this->head->id,
            'approved_at' => now(),
        ]);
    }

    public function test_head_reports_internal_exposes_financial_cards(): void
    {
        $this->op('sales', 1000);

        $res = $this->actingAs($this->head, 'sanctum')->getJson('/api/v1/head/reports/internal');
        $res->assertOk();
        $cards = collect($res->json('meta.financialReports'));
        $this->assertTrue($cards->pluck('key')->contains('pl-by-brand'));
        $this->assertTrue($cards->pluck('key')->contains('branch-compare'));
    }
}
