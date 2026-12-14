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
use Modules\Admin\Models\AsabSupplier;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Employee;
use Modules\Admin\Models\Operation;
use Modules\Admin\Services\IdentityMapService;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\BrandOwner\Models\BrandOwner;
use Modules\Cashier\Models\Cashier;
use Modules\Expense\Models\Category;
use Modules\Expense\Models\Supplier;
use Modules\Purchase\Models\BranchInventory;
use Modules\Purchase\Models\BranchItem;
use Modules\Purchase\Models\Item;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Models\PurchaseOrderItem;
use Modules\Shift\Enums\ShiftStatus;
use Modules\Shift\Models\CashierShift;
use Modules\Shift\Models\Shift;
use Tests\TestCase;

/**
 * Wave 8 XT-40:
 * Real Financial, Inventory & Operational Latency Benchmark.
 * Executes 10 real write operations and 30 real read operations across actual
 * financial, inventory, purchase, shift, employee statement, and ERP preview/batch
 * endpoints, measuring individual wall-clock latency via hrtime(true), asserting
 * 0 unexpected errors (all 2xx), and emitting structured JSON + Markdown evidence.
 */
class Wave8Xt40RealOperationsLatencyTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $company;

    private AsabBrand $brand;

    private Branch $branch;

    private AsabUser $accountant;

    private AsabUser $head;

    private AsabUser $branchUser;

    private AsabUser $procurementUser;

    private BranchManager $manager;

    private Cashier $cashier;

    private BrandOwner $brandOwner;

    private Employee $employee;

    private Item $flour;

    private Supplier $expenseSupplier;

    private Supplier $purchaseSupplier;

    private CashierShift $timedShift;

    private PurchaseOrder $acceptedPo;

    private PurchaseOrderItem $acceptedPoItem;

    private Operation $finalSalesOp;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
        DB::statement('PRAGMA defer_foreign_keys = ON');

        $this->company = AsabCompany::create([
            'name' => 'Wave 8 XT-40 Latency Co',
            'plan' => 'Professional',
            'status' => 'active',
        ]);
        $this->brand = AsabBrand::create([
            'company_id' => $this->company->id,
            'name' => 'Wave 8 XT-40 Brand',
            'sub_status' => 'active',
            'status' => 'active',
        ]);
        $this->branch = Branch::factory()->create([
            'name' => 'XT-40 Branch',
            'asab_brand_id' => $this->brand->id,
            'asab_company_id' => $this->company->id,
        ]);

        $this->accountant = $this->makeUser('xt40-acc', 'accountant', 'all', [$this->branch->id]);
        $this->head = $this->makeUser('xt40-head', 'head', 'all');
        $this->branchUser = $this->makeUser('xt40-branch', 'branch', 'branch', [$this->branch->id]);
        $this->procurementUser = $this->makeUser('xt40-proc', 'procurement', 'all');

        $this->manager = BranchManager::factory()->create([
            'branch_id' => $this->branch->id,
            'is_active' => true,
            'status' => 'active',
        ]);
        app(IdentityMapService::class)->link(
            AsabIdentityMap::ENTITY_BRANCH_MANAGER,
            'asab_user',
            (string) $this->branchUser->id,
            'branch_manager',
            (string) $this->manager->id,
            $this->company->id,
            'email',
            $this->branchUser->email,
        );

        $this->cashier = Cashier::factory()->create([
            'branch_id' => $this->branch->id,
            'created_by' => $this->manager->id,
        ]);

        $this->brandOwner = BrandOwner::create([
            'name' => 'XT-40 Brand Owner',
            'email' => 'xt40-owner-'.Str::uuid().'@erp.test',
            'phone' => '0500000444',
            'password' => 'synthetic-test-password',
            'is_active' => true,
            'is_first_login' => false,
            'status' => 'active',
        ]);
        $ownerAsabUser = $this->makeUser('xt40-owner', 'brand-owner', 'brand');
        $ownerRole = AsabUserRole::where('user_id', $ownerAsabUser->id)->firstOrFail();
        $ownerRole->forceFill(['brand_ids' => [$this->brand->id]])->save();
        app(IdentityMapService::class)->link(
            AsabIdentityMap::ENTITY_BRAND_OWNER,
            'asab_user',
            (string) $ownerAsabUser->id,
            'brand_owner',
            (string) $this->brandOwner->id,
            $this->company->id,
            'email',
            $this->brandOwner->email,
        );

        // Seed baseline employee + movement for statement reads
        $this->employee = Employee::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'emp_number' => 'XT40-1001',
            'name' => 'XT-40 Employee',
            'role' => 'كاشير',
            'monthly_salary' => 300000,
            'status' => 'active',
        ]);
        $this->actingAs($this->accountant, 'sanctum')
            ->postJson('/api/v1/accountant/employees/'.$this->employee->id.'/movements', [
                'movementType' => 'debit',
                'amount' => 2500,
                'category' => 'advance',
                'description' => 'XT-40 baseline advance',
                'date' => '2026-12-14',
            ], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertCreated();

        // Seed baseline custody balance (500 SAR) so timed custody expense succeeds
        $fundReq = $this->actingAs($this->manager, 'sanctum')
            ->postJson('/api/custody/request-cashin', [
                'requestedAmount' => 500,
                'purpose' => 'XT-40 baseline custody',
                'preferredReceiptMethod' => 'bank_transfer',
            ])
            ->assertCreated();
        $fundReqId = (string) $fundReq->json('data.requestId');
        $this->actingAs($this->brandOwner, 'sanctum')
            ->postJson("/api/custody/requests/{$fundReqId}/approve")
            ->assertOk();
        $this->actingAs($this->accountant, 'sanctum')
            ->post('/api/custody/requests/'.$fundReqId.'/execute', [
                'transferReference' => 'XT40-BASE-CUST-01',
                'proof' => UploadedFile::fake()->create('xt40_base_proof.pdf', 10, 'application/pdf'),
            ], ['Accept' => 'application/json'])
            ->assertOk();
        $this->actingAs($this->manager, 'sanctum')
            ->postJson("/api/custody/requests/{$fundReqId}/confirm-receipt")
            ->assertOk();

        // Seed suppliers, categories, and catalog items
        $this->expenseSupplier = Supplier::create([
            'branch_manager_id' => $this->manager->id,
            'name' => 'XT-40 Expense Supplier',
            'phone' => '0500000555',
        ]);
        AsabSupplier::create([
            'company_id' => $this->company->id,
            'brand_id' => $this->brand->id,
            'name' => $this->expenseSupplier->name,
            'status' => 'active',
        ])->forceFill(['legacy_supplier_id' => $this->expenseSupplier->id])->save();

        Category::create([
            'branch_manager_id' => $this->manager->id,
            'name' => 'XT-40 Ops Expense',
        ]);

        $this->purchaseSupplier = Supplier::forceCreate([
            'name' => 'XT-40 Purchase Supplier',
            'email' => 'xt40-pur-sup@erp.test',
            'is_active' => true,
        ]);
        AsabSupplier::create([
            'company_id' => $this->company->id,
            'brand_id' => $this->brand->id,
            'name' => $this->purchaseSupplier->name,
            'status' => 'active',
        ])->forceFill(['legacy_supplier_id' => $this->purchaseSupplier->id])->save();

        $this->flour = Item::create([
            'name' => 'XT-40 Flour',
            'code' => 'XT40-FLR',
            'unit_of_measurement' => 'kg',
            'is_active' => true,
        ]);
        BranchItem::create([
            'branch_id' => $this->branch->id,
            'item_id' => $this->flour->id,
            'quantity' => 50,
            'price' => 20,
            'unit_price' => 20,
        ]);
        BranchInventory::create([
            'branch_id' => $this->branch->id,
            'item_id' => $this->flour->id,
            'available_quantity' => 50,
        ]);

        // Pre-create shift ready to start & end during timed writes
        $shiftTemplate = Shift::factory()->create([
            'branch_id' => $this->branch->id,
            'start_time' => '00:00:00',
            'end_time' => '23:59:59',
            'is_active' => true,
        ]);
        $this->timedShift = CashierShift::create([
            'shift_id' => $shiftTemplate->id,
            'cashier_id' => $this->cashier->id,
            'shift_date' => now()->toDateString(),
            'status' => ShiftStatus::NOT_STARTED,
            'opening_balance' => '0.00',
        ]);

        // Pre-create an accepted PO ready for timed receipt start
        $poRes = $this->actingAs($this->manager, 'sanctum')
            ->postJson('/api/v1/purchase/orders', [
                'is_draft' => false,
                'direct_supplier' => [[
                    'supplier_id' => $this->purchaseSupplier->id,
                    'quality_level' => 'standard',
                    'notification_channels' => ['email'],
                    'items' => [[
                        'item_id' => $this->flour->id,
                        'quantity' => 5,
                    ]],
                ]],
            ], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertCreated();
        $this->acceptedPo = PurchaseOrder::findOrFail((string) $poRes->json('data.0.id'));
        $this->acceptedPoItem = PurchaseOrderItem::where('purchase_order_id', $this->acceptedPo->id)->firstOrFail();

        $this->actingAs($this->procurementUser, 'sanctum')
            ->postJson("/api/v1/company/me/procurement/purchase-orders/{$this->acceptedPo->id}/manual-supplier-response", [
                'decision' => 'accepted',
                'source' => 'phone',
                'respondedAt' => '2026-12-14T08:00:00Z',
            ], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertOk();

        // Pre-create a finalized sales operation ready for timed ERP batch export
        $baseSalesRes = $this->actingAs($this->branchUser, 'sanctum')
            ->postJson('/api/v1/company/me/branch/upload', [
                'reportType' => 'sales',
                'salesHalalas' => 23000,
                'netHalalas' => 20000,
                'vatHalalas' => 3000,
            ], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertCreated();
        $this->finalSalesOp = Operation::findOrFail((string) $baseSalesRes->json('createdOperationId'));
        $this->finalSalesOp->update(['operation_date' => '2026-12-14 10:00:00']);

        $this->actingAs($this->accountant, 'sanctum')
            ->postJson('/api/v1/company/me/operations/'.$this->finalSalesOp->id.'/approve')
            ->assertOk();
        $this->actingAs($this->head, 'sanctum')
            ->postJson('/api/v1/company/me/operations/'.$this->finalSalesOp->id.'/final-approve', [], [
                'Idempotency-Key' => 'xt40-base-final-'.$this->finalSalesOp->id,
            ])
            ->assertOk();
    }

    public function test_xt40_real_30_reads_and_10_writes_latency_benchmark(): void
    {
        $writes = [];
        $reads = [];
        $unexpectedErrors = [];

        // ── 10 REAL WRITE OPERATIONS ────────────────────────────────────────────
        $writeSpecs = [
            ['id' => 'W01', 'domain' => 'shifts', 'name' => 'Shift start by manager', 'method' => 'POST', 'path' => '/api/v1/branch-manager/shifts/start-by-manager/'.$this->timedShift->id, 'actor' => $this->manager, 'payload' => [], 'headers' => []],
            ['id' => 'W02', 'domain' => 'shifts', 'name' => 'Shift end with cash count', 'method' => 'POST', 'path' => '/api/v1/branch-manager/shifts/'.$this->timedShift->id.'/end', 'actor' => $this->manager, 'payload' => ['total_sales' => '115.00', 'cash_collected' => '115.00', 'counted_cash' => '115.00'], 'headers' => ['Idempotency-Key' => (string) Str::uuid()]],
            ['id' => 'W03', 'domain' => 'sales', 'name' => 'Branch sales upload', 'method' => 'POST', 'path' => '/api/v1/company/me/branch/upload', 'actor' => $this->branchUser, 'payload' => ['reportType' => 'sales', 'salesHalalas' => 11500, 'netHalalas' => 10000, 'vatHalalas' => 1500], 'headers' => ['Idempotency-Key' => (string) Str::uuid()]],
            ['id' => 'W04', 'domain' => 'custody', 'name' => 'Custody cashin request', 'method' => 'POST', 'path' => '/api/custody/request-cashin', 'actor' => $this->manager, 'payload' => ['requestedAmount' => 250, 'purpose' => 'XT-40 timed cashin', 'preferredReceiptMethod' => 'bank_transfer'], 'headers' => []],
            ['id' => 'W05', 'domain' => 'custody', 'name' => 'Custody quick-cash expense', 'method' => 'POST', 'path' => '/api/branch-manager/expenses/quick-cash', 'actor' => $this->manager, 'payload' => ['expense_date' => '2026-12-14', 'expense_name' => 'XT-40 Ops Expense', 'total_amount' => 45.00, 'payment_method' => 'custody', 'supplier_id' => $this->expenseSupplier->id, 'is_draft' => false, 'items' => [['title' => 'XT-40 Item', 'amount' => 45.00]]], 'headers' => ['Idempotency-Key' => (string) Str::uuid()]],
            ['id' => 'W06', 'domain' => 'purchases', 'name' => 'Purchase order create', 'method' => 'POST', 'path' => '/api/v1/purchase/orders', 'actor' => $this->manager, 'payload' => ['is_draft' => false, 'direct_supplier' => [['supplier_id' => $this->purchaseSupplier->id, 'quality_level' => 'standard', 'notification_channels' => ['email'], 'items' => [['item_id' => $this->flour->id, 'quantity' => 2]]]]], 'headers' => ['Idempotency-Key' => (string) Str::uuid()]],
            ['id' => 'W07', 'domain' => 'purchases', 'name' => 'Purchase receipt start', 'method' => 'POST', 'path' => '/api/v1/purchase/receiving/orders/'.$this->acceptedPo->id.'/start', 'actor' => $this->manager, 'payload' => ['items' => [['item_id' => $this->acceptedPoItem->id, 'quantity_received' => 5, 'quality' => 'normal']]], 'headers' => ['Idempotency-Key' => (string) Str::uuid()]],
            ['id' => 'W08', 'domain' => 'inventory', 'name' => 'Branch inventory count upload', 'method' => 'POST', 'path' => '/api/v1/branch/upload/inventory', 'actor' => $this->branchUser, 'payload' => ['date' => '2026-12-14', 'items' => [['itemId' => (string) $this->flour->id, 'name' => 'XT-40 Flour', 'unit' => 'kg', 'expectedQty' => 50, 'actualQty' => 49, 'unitPriceHalalas' => 2000]]], 'headers' => ['Idempotency-Key' => (string) Str::uuid()]],
            ['id' => 'W09', 'domain' => 'inventory', 'name' => 'Branch waste upload', 'method' => 'POST', 'path' => '/api/v1/branch/upload/waste', 'actor' => $this->branchUser, 'payload' => ['date' => '2026-12-14', 'products' => [['itemId' => (string) $this->flour->id, 'name' => 'XT-40 Flour', 'classification' => 'expired', 'qty' => 1, 'value' => 2000, 'responsibility' => 'branch']]], 'headers' => ['Idempotency-Key' => (string) Str::uuid()]],
            ['id' => 'W10', 'domain' => 'erp', 'name' => 'ERP batch export', 'method' => 'POST', 'path' => '/api/v1/erp/batches', 'actor' => $this->head, 'payload' => ['operationIds' => [$this->finalSalesOp->id]], 'headers' => ['Idempotency-Key' => 'xt40-erp-batch-'.Str::uuid()]],
        ];

        foreach ($writeSpecs as $spec) {
            $t0 = hrtime(true);
            $res = $this->actingAs($spec['actor'], 'sanctum')
                ->postJson($spec['path'], $spec['payload'], $spec['headers']);
            $ms = round((hrtime(true) - $t0) / 1_000_000, 3);
            $status = $res->getStatusCode();

            $entry = [
                'id' => $spec['id'],
                'type' => 'write',
                'domain' => $spec['domain'],
                'name' => $spec['name'],
                'method' => $spec['method'],
                'path' => $spec['path'],
                'status' => $status,
                'latency_ms' => $ms,
            ];
            $writes[] = $entry;
            if ($status < 200 || $status >= 300) {
                $unexpectedErrors[] = $entry + ['body' => substr((string) $res->getContent(), 0, 400)];
            }
        }

        // ── 30 REAL READ OPERATIONS ─────────────────────────────────────────────
        $readSpecs = [
            // Financial / Dashboard / Operations / Custody (10)
            ['id' => 'R01', 'domain' => 'financial', 'name' => 'Accountant dashboard', 'path' => '/api/v1/accountant/dashboard', 'actor' => $this->accountant],
            ['id' => 'R02', 'domain' => 'financial', 'name' => 'Accountant operations list', 'path' => '/api/v1/accountant/operations', 'actor' => $this->accountant],
            ['id' => 'R03', 'domain' => 'financial', 'name' => 'Accountant sales KPIs', 'path' => '/api/v1/accountant/sales/kpis', 'actor' => $this->accountant],
            ['id' => 'R04', 'domain' => 'financial', 'name' => 'Accountant sales day completeness', 'path' => '/api/v1/accountant/sales/day-completeness', 'actor' => $this->accountant],
            ['id' => 'R05', 'domain' => 'financial', 'name' => 'Accountant expenses KPIs', 'path' => '/api/v1/accountant/expenses/kpis', 'actor' => $this->accountant],
            ['id' => 'R06', 'domain' => 'financial', 'name' => 'Accountant cash custody index', 'path' => '/api/v1/accountant/cash-custody', 'actor' => $this->accountant],
            ['id' => 'R07', 'domain' => 'financial', 'name' => 'Head dashboard', 'path' => '/api/v1/head/dashboard', 'actor' => $this->head],
            ['id' => 'R08', 'domain' => 'financial', 'name' => 'Head pending operations', 'path' => '/api/v1/head/operations/pending', 'actor' => $this->head],
            ['id' => 'R09', 'domain' => 'financial', 'name' => 'Head final-approved operations', 'path' => '/api/v1/head/operations/final-approved', 'actor' => $this->head],
            ['id' => 'R10', 'domain' => 'financial', 'name' => 'Operation detail show', 'path' => '/api/v1/operations/'.$this->finalSalesOp->id, 'actor' => $this->accountant],

            // Inventory / Waste / Assets (6)
            ['id' => 'R11', 'domain' => 'inventory', 'name' => 'Accountant inventory index', 'path' => '/api/v1/accountant/inventory', 'actor' => $this->accountant],
            ['id' => 'R12', 'domain' => 'inventory', 'name' => 'Accountant inventory catalog', 'path' => '/api/v1/accountant/inventory/catalog', 'actor' => $this->accountant],
            ['id' => 'R13', 'domain' => 'inventory', 'name' => 'Accountant inventory brands', 'path' => '/api/v1/accountant/inventory/brands', 'actor' => $this->accountant],
            ['id' => 'R14', 'domain' => 'inventory', 'name' => 'Inventory branch daily list', 'path' => '/api/v1/accountant/inventory/branches/'.$this->branch->id.'/daily-list', 'actor' => $this->accountant],
            ['id' => 'R15', 'domain' => 'inventory', 'name' => 'Accountant waste index', 'path' => '/api/v1/accountant/waste', 'actor' => $this->accountant],
            ['id' => 'R16', 'domain' => 'inventory', 'name' => 'Accountant assets index', 'path' => '/api/v1/accountant/assets', 'actor' => $this->accountant],

            // Purchases / Procurement (5)
            ['id' => 'R17', 'domain' => 'purchases', 'name' => 'Accountant purchases board', 'path' => '/api/v1/purchases', 'actor' => $this->accountant],
            ['id' => 'R18', 'domain' => 'purchases', 'name' => 'Accountant purchase returns', 'path' => '/api/v1/purchases/returns', 'actor' => $this->accountant],
            ['id' => 'R19', 'domain' => 'purchases', 'name' => 'Procurement overview', 'path' => '/api/v1/procurement/overview', 'actor' => $this->procurementUser],
            ['id' => 'R20', 'domain' => 'purchases', 'name' => 'Procurement purchase orders', 'path' => '/api/v1/procurement/purchase-orders', 'actor' => $this->procurementUser],
            ['id' => 'R21', 'domain' => 'purchases', 'name' => 'Procurement items catalog', 'path' => '/api/v1/procurement/items', 'actor' => $this->procurementUser],

            // Shifts / Branch Ops (4)
            ['id' => 'R22', 'domain' => 'shifts', 'name' => 'Accountant shifts live', 'path' => '/api/v1/accountant/shifts/live', 'actor' => $this->accountant],
            ['id' => 'R23', 'domain' => 'shifts', 'name' => 'Accountant shifts history', 'path' => '/api/v1/accountant/shifts/history', 'actor' => $this->accountant],
            ['id' => 'R24', 'domain' => 'shifts', 'name' => 'Branch overview', 'path' => '/api/v1/branch/overview', 'actor' => $this->branchUser],
            ['id' => 'R25', 'domain' => 'shifts', 'name' => 'Branch inventory items', 'path' => '/api/v1/branch/inventory-items', 'actor' => $this->branchUser],

            // Employees / Statements (3)
            ['id' => 'R26', 'domain' => 'employees', 'name' => 'Accountant employees list', 'path' => '/api/v1/accountant/employees', 'actor' => $this->accountant],
            ['id' => 'R27', 'domain' => 'employees', 'name' => 'Employee ledger statement', 'path' => '/api/v1/accountant/employees/'.$this->employee->id.'/statement?month=2026-12', 'actor' => $this->accountant],
            ['id' => 'R28', 'domain' => 'employees', 'name' => 'Employee shift custody statement', 'path' => '/api/v1/accountant/employees/'.$this->employee->id.'/shift-custody-statement', 'actor' => $this->accountant],

            // ERP Preview & Batches (2)
            ['id' => 'R29', 'domain' => 'erp', 'name' => 'Company ERP preview', 'path' => '/api/v1/company/me/erp/preview', 'actor' => $this->head],
            ['id' => 'R30', 'domain' => 'erp', 'name' => 'Head ERP batches list', 'path' => '/api/v1/head/erp/batches', 'actor' => $this->head],
        ];

        foreach ($readSpecs as $spec) {
            $t0 = hrtime(true);
            $res = $this->actingAs($spec['actor'], 'sanctum')
                ->getJson($spec['path']);
            $ms = round((hrtime(true) - $t0) / 1_000_000, 3);
            $status = $res->getStatusCode();

            $entry = [
                'id' => $spec['id'],
                'type' => 'read',
                'domain' => $spec['domain'],
                'name' => $spec['name'],
                'method' => 'GET',
                'path' => $spec['path'],
                'status' => $status,
                'latency_ms' => $ms,
            ];
            $reads[] = $entry;
            if ($status < 200 || $status >= 300) {
                $unexpectedErrors[] = $entry + ['body' => substr((string) $res->getContent(), 0, 400)];
            }
        }

        $readStats = $this->computeStats(array_column($reads, 'latency_ms'));
        $writeStats = $this->computeStats(array_column($writes, 'latency_ms'));
        $combinedStats = $this->computeStats(array_merge(
            array_column($reads, 'latency_ms'),
            array_column($writes, 'latency_ms'),
        ));

        $report = [
            'benchmark' => 'XT-40 Real Financial, Inventory & Operational Latency',
            'executed_at' => now()->toIso8601String(),
            'counts' => [
                'reads' => count($reads),
                'writes' => count($writes),
                'combined' => count($reads) + count($writes),
                'unexpected_errors' => count($unexpectedErrors),
            ],
            'summary_ms' => [
                'reads' => $readStats,
                'writes' => $writeStats,
                'combined' => $combinedStats,
            ],
            'unexpected_errors' => $unexpectedErrors,
            'operations' => [
                'writes' => $writes,
                'reads' => $reads,
            ],
        ];

        $this->writeEvidence($report);

        $this->assertCount(30, $reads);
        $this->assertCount(10, $writes);
        $this->assertSame(
            0,
            count($unexpectedErrors),
            'Unexpected non-2xx responses: '.json_encode($unexpectedErrors, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
        );
    }

    /**
     * @param  array<int, float>  $values
     * @return array{count:int, min_ms:float, avg_ms:float, p95_ms:float, max_ms:float}
     */
    private function computeStats(array $values): array
    {
        sort($values, SORT_NUMERIC);
        $n = count($values);
        $p95Index = max(0, (int) ceil(0.95 * $n) - 1);

        return [
            'count' => $n,
            'min_ms' => round($values[0], 3),
            'avg_ms' => round(array_sum($values) / $n, 3),
            'p95_ms' => round($values[$p95Index], 3),
            'max_ms' => round($values[$n - 1], 3),
        ];
    }

    /** @param array<string, mixed> $report */
    private function writeEvidence(array $report): void
    {
        $jsonPath = (string) (getenv('XT40_OUTPUT_JSON')
            ?: 'D:\\claude\\ASSAB ERP GITHUB BACKEND ANTIGRAVITY\\12 problem\\ASSAB_V14_WAVE8\\evidence\\agent1\\xt40_real_ops_latency.json');
        $dir = dirname($jsonPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        file_put_contents($jsonPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");

        $mdPath = preg_replace('/\.json$/i', '.md', $jsonPath) ?: ($jsonPath.'.md');
        $r = $report['summary_ms']['reads'];
        $w = $report['summary_ms']['writes'];
        $c = $report['summary_ms']['combined'];

        $lines = [
            '# XT-40 Real Operations Latency Summary',
            '',
            '- Executed At: `'.$report['executed_at'].'`',
            '- Total Operations: `'.$report['counts']['combined'].'` (`'.$report['counts']['reads'].'` reads + `'.$report['counts']['writes'].'` writes)',
            '- Unexpected Errors: `'.$report['counts']['unexpected_errors'].'`',
            '',
            '## Latency Summary (ms)',
            '',
            '| Bucket | Count | Min (ms) | Avg (ms) | P95 (ms) | Max (ms) |',
            '| --- | ---: | ---: | ---: | ---: | ---: |',
            "| Reads | {$r['count']} | {$r['min_ms']} | {$r['avg_ms']} | {$r['p95_ms']} | {$r['max_ms']} |",
            "| Writes | {$w['count']} | {$w['min_ms']} | {$w['avg_ms']} | {$w['p95_ms']} | {$w['max_ms']} |",
            "| Combined | {$c['count']} | {$c['min_ms']} | {$c['avg_ms']} | {$c['p95_ms']} | {$c['max_ms']} |",
            '',
            '## Individual Operations',
            '',
            '| ID | Type | Domain | Method | Endpoint | Status | Latency (ms) |',
            '| --- | --- | --- | --- | --- | ---: | ---: |',
        ];

        foreach (array_merge($report['operations']['writes'], $report['operations']['reads']) as $op) {
            $lines[] = "| {$op['id']} | {$op['type']} | {$op['domain']} | {$op['method']} | `{$op['path']}` | {$op['status']} | {$op['latency_ms']} |";
        }

        file_put_contents($mdPath, implode("\n", $lines)."\n");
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
        AsabUserRole::create([
            'user_id' => $user->id,
            'role_key' => $role,
            'scope' => $scope,
            'branch_ids' => $branchIds,
        ]);
        CompanyUser::create([
            'user_id' => $user->id,
            'company_id' => $this->company->id,
            'role_key' => $role,
            'status' => 'active',
        ]);

        return $user;
    }
}
