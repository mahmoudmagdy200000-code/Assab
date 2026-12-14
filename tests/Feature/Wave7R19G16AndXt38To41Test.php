<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Admin\Models\ApprovalStep;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\ErpBatch;
use Modules\Admin\Models\Operation;
use Modules\Admin\Models\Shift;
use Modules\Admin\Services\ExportService;
use Modules\Branch\Models\Branch;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Models\ReturnOrder;
use Modules\Purchase\Models\ReturnOrderItem;
use Modules\Purchase\Services\DirectPurchaseReturnService;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * R19 / G16 local synthetic verification for XT-38 through XT-41.
 * Exercises real Laravel controllers, middleware, idempotency, DB transactions,
 * and XLSX exports in an isolated local test environment (no real ERP/staging).
 */
class Wave7R19G16AndXt38To41Test extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $company;

    private Branch $branch;

    private AsabUser $head;

    private AsabUser $accountant;

    private string $outputDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->outputDirectory = (string) (getenv('WAVE7_TEST_OUTPUT_DIR') ?: storage_path('framework/testing/r03_g16'));
        if (! is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0775, true);
        }

        $this->company = AsabCompany::create(['name' => 'G16 Synthetic Co', 'plan' => 'Professional', 'status' => 'active']);
        $brand = AsabBrand::create(['company_id' => $this->company->id, 'name' => 'G16 Synthetic Brand', 'status' => 'active']);
        $this->branch = Branch::factory()->create(['asab_brand_id' => $brand->id, 'asab_company_id' => $this->company->id]);
        $this->head = $this->makeUser('head-g16', 'head');
        $this->accountant = $this->makeUser('acc-g16', 'accountant');
    }

    public function test_xt38_error_handling_and_idempotent_retry_after_response_drop(): void
    {
        $op = $this->makeOperation('sales', 11500, Operation::STATUS_FINAL);

        // 403: non-head (accountant) cannot create/export ERP batch
        $this->actingAs($this->accountant, 'sanctum')
            ->postJson('/api/v1/erp/batches', ['operationIds' => [$op->id]])
            ->assertStatus(403);
        $this->assertSame(0, ErpBatch::count());

        // 422: non-existent/ineligible operationIds fails closed without mutating state
        $this->actingAs($this->head, 'sanctum')
            ->postJson('/api/v1/erp/batches', ['operationIds' => ['00000000-0000-0000-0000-000000000000']])
            ->assertStatus(422);
        $this->assertSame(0, ErpBatch::count());

        // Simulated response drop: client sends same Idempotency-Key twice
        $headers = ['Idempotency-Key' => 'xt38-drop-key-001'];
        $first = $this->actingAs($this->head, 'sanctum')
            ->withHeaders($headers)
            ->postJson('/api/v1/erp/batches', ['operationIds' => [$op->id]])
            ->assertCreated()
            ->json();

        $second = $this->actingAs($this->head, 'sanctum')
            ->withHeaders($headers)
            ->postJson('/api/v1/erp/batches', ['operationIds' => [$op->id]])
            ->assertCreated()
            ->json();

        $this->assertSame($first['batches'][0]['batchId'], $second['batches'][0]['batchId']);
        $this->assertSame(1, ErpBatch::count());
        $this->assertSame(1, ApprovalStep::where('stage_id', 'erp')->count());
        $this->assertTrue((bool) $op->fresh()->erp_posted);
    }

    public function test_xt39_conflicting_decisions_and_duplicate_export_fail_closed(): void
    {
        $op = $this->makeOperation('waste', 4200, Operation::STATUS_PENDING);

        // Stage 1: Accountant approves pending operation
        $this->actingAs($this->accountant, 'sanctum')
            ->postJson('/api/v1/company/me/operations/'.$op->id.'/approve')
            ->assertOk();

        // Decision 1: Head final-approves the accountant-approved operation
        $this->actingAs($this->head, 'sanctum')
            ->postJson('/api/v1/company/me/operations/'.$op->id.'/final-approve')
            ->assertOk();

        $this->assertSame(Operation::STATUS_FINAL, $op->fresh()->status);

        // Decision 2 (conflicting): Head tries to reject the already final-approved operation
        $this->actingAs($this->head, 'sanctum')
            ->postJson('/api/v1/company/me/operations/'.$op->id.'/reject', [
                'reason' => 'XT39 conflicting decision test reject',
            ])
            ->assertStatus(409);

        $this->assertSame(Operation::STATUS_FINAL, $op->fresh()->status);

        // Competing ERP batch export on same operation with two different idempotency keys
        $first = $this->actingAs($this->head, 'sanctum')
            ->withHeaders(['Idempotency-Key' => 'xt39-export-1'])
            ->postJson('/api/v1/erp/batches', ['operationIds' => [$op->id]])
            ->assertCreated()
            ->json();

        $this->actingAs($this->head, 'sanctum')
            ->withHeaders(['Idempotency-Key' => 'xt39-export-2'])
            ->postJson('/api/v1/erp/batches', ['operationIds' => [$op->id]])
            ->assertStatus(422);

        $this->assertSame(1, ErpBatch::count());
        $this->assertSame($first['batches'][0]['batchId'], $op->fresh()->erp_batch_id);
    }

    public function test_xt40_thirty_reads_ten_submissions_latency_p95_and_zero_errors(): void
    {
        $ops = [];
        for ($i = 0; $i < 10; $i++) {
            $ops[] = $this->makeOperation('sales', 1000 + ($i * 100), Operation::STATUS_FINAL);
        }

        $writeLatenciesMs = [];
        $readLatenciesMs = [];
        $errors = 0;

        // 10 write submissions (one ERP batch export per operation)
        foreach ($ops as $idx => $op) {
            $start = hrtime(true);
            $res = $this->actingAs($this->head, 'sanctum')
                ->withHeaders(['Idempotency-Key' => 'xt40-write-'.$idx])
                ->postJson('/api/v1/erp/batches', ['operationIds' => [$op->id]]);
            $elapsedMs = (hrtime(true) - $start) / 1_000_000;
            $writeLatenciesMs[] = round($elapsedMs, 2);
            if ($res->getStatusCode() >= 400) {
                $errors++;
            }
        }

        // 30 reads across operations list, ERP batches list, and batch status
        $batchIds = ErpBatch::pluck('id')->all();
        for ($r = 0; $r < 30; $r++) {
            $start = hrtime(true);
            if ($r % 3 === 0) {
                $res = $this->actingAs($this->head, 'sanctum')->getJson('/api/v1/head/operations/pending');
            } elseif ($r % 3 === 1) {
                $res = $this->actingAs($this->head, 'sanctum')->getJson('/api/v1/head/erp/batches');
            } else {
                $batchId = $batchIds[$r % count($batchIds)];
                $res = $this->actingAs($this->head, 'sanctum')->getJson('/api/v1/erp/batches/'.$batchId.'/status');
            }
            $elapsedMs = (hrtime(true) - $start) / 1_000_000;
            $readLatenciesMs[] = round($elapsedMs, 2);
            if ($res->getStatusCode() >= 400) {
                $errors++;
            }
        }

        $readStats = $this->latencyStats($readLatenciesMs);
        $writeStats = $this->latencyStats($writeLatenciesMs);

        $this->assertSame(0, $errors, 'XT-40 must complete 30 reads + 10 writes with 0 errors.');
        $this->assertCount(30, $readLatenciesMs);
        $this->assertCount(10, $writeLatenciesMs);
        $this->assertSame(10, ErpBatch::where('status', 'exported')->count());

        $reportPath = $this->outputDirectory.DIRECTORY_SEPARATOR.'xt40-performance-metrics.json';
        file_put_contents($reportPath, json_encode([
            'test' => 'XT-40 local isolated Laravel HTTP testbench',
            'reads_count' => count($readLatenciesMs),
            'writes_count' => count($writeLatenciesMs),
            'error_count' => $errors,
            'error_rate_pct' => 0.0,
            'read_latency_ms' => $readStats,
            'write_latency_ms' => $writeStats,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL);
    }

    public function test_xt41_integrated_operational_day_across_six_workflows(): void
    {
        // 1. Sales (115.00 SAR = 100.00 net + 15.00 VAT)
        $sale = $this->makeOperation('sales', 11500, Operation::STATUS_FINAL, [
            'source_id' => 'XT41-SRC-SALE-01',
            'payload' => ['grossHalalas' => 11500, 'netHalalas' => 10000, 'vatHalalas' => 1500],
        ]);
        // 2. Expense
        $expense = $this->makeOperation('expenses', 1250, Operation::STATUS_FINAL, [
            'source_id' => 'XT41-SRC-EXP-01',
            'payload' => ['vendor' => 'XT41 Vendor', 'invNum' => 'XT41-INV-01', 'verified' => true],
        ]);
        // 3. Purchase + Purchase Return Credit Note
        $purchase = $this->makeOperation('purchases', 6000, Operation::STATUS_FINAL, [
            'source_id' => 'XT41-SRC-PO-01',
            'payload' => ['items' => [['sku' => 'XT41-P1', 'name' => 'Flour', 'qty' => 3, 'unitCostHalalas' => 2000]]],
        ]);
        $po = PurchaseOrder::create([
            'order_number' => 'XT41-PO-01',
            'order_type' => 'direct_supplier',
            'status' => 'closed',
            'branch_id' => $this->branch->id,
            'requested_by' => $this->head->id,
            'sourceable_type' => 'synthetic_xt41',
            'sourceable_id' => (string) Str::uuid(),
            'subtotal' => 50,
            'tax_amount' => 0,
            'total_amount' => 50,
        ]);
        $ret = ReturnOrder::create([
            'return_number' => 'XT41-RET-01',
            'purchase_order_id' => $po->id,
            'branch_id' => $this->branch->id,
            'created_by' => $this->head->id,
            'return_date' => '2026-12-14',
            'status' => 'closed',
            'required_action' => 'credit_future_order',
            'total_return_amount' => 50,
        ]);
        $retItem = ReturnOrderItem::create([
            'return_order_id' => $ret->id,
            'item_name' => 'XT41 Returned Flour',
            'return_quantity' => 2,
            'unit_of_measurement' => 'piece',
            'quality_reason' => 'normal',
            'unit_price' => 25,
            'return_amount' => 50,
        ]);
        app(DirectPurchaseReturnService::class)->queueForErp($ret, $this->head, [
            'total_halalas' => 5000,
            'document_type' => 'credit_note',
            'document_ref' => 'XT41-CN-01',
            'approval_ids' => [],
            'line_halalas' => [$retItem->id => 5000],
        ]);
        $creditOp = Operation::where('source_module', 'purchase_return')->where('source_id', $ret->id)->firstOrFail();
        // 4. Inventory
        $inventory = $this->makeOperation('inventory', 0, Operation::STATUS_FINAL, [
            'source_id' => 'XT41-SRC-INV-01',
            'payload' => ['items' => [['sku' => 'XT41-STK-1', 'name' => 'Sugar', 'category' => 'stock', 'unit' => 'kg', 'expectedQty' => 10, 'actualQty' => 8, 'unitPriceHalalas' => 500]]],
        ]);
        // 5. Waste
        $waste = $this->makeOperation('waste', 7550, Operation::STATUS_FINAL, [
            'source_id' => 'XT41-SRC-WASTE-01',
            'payload' => ['products' => [['sku' => 'XT41-W1', 'name' => 'Milk', 'classification' => 'expired', 'qty' => 3, 'value' => 7550, 'responsibility' => 'branch']]],
        ]);
        // 6. Shift
        $shift = Shift::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'role' => Shift::ROLE_CASHIER,
            'shift_type' => 'XT41 cashier close',
            'started_at' => '2026-12-14 08:00:00',
            'ended_at' => '2026-12-14 16:00:00',
            'status' => 'closed',
            'orders_count' => 1,
            'sales_amount' => 11500,
            'cash_expected' => 11500,
            'cash_actual' => 11500,
            'variance' => 0,
        ]);

        // Export all 6 operations to ERP batches
        $batchRes = $this->actingAs($this->head, 'sanctum')
            ->postJson('/api/v1/erp/batches', [
                'operationIds' => [$sale->id, $expense->id, $purchase->id, $creditOp->id, $inventory->id, $waste->id],
            ])
            ->assertCreated()
            ->json();

        $this->assertSame(5, $batchRes['count']); // sales, expenses, purchases (2 ops), inventory, waste
        $this->assertSame(6, Operation::where('erp_posted', true)->count());

        // Export XLSX files and verify integrity
        $export = app(ExportService::class);
        $salesRows = $this->readXlsx($export->operations('xlsx', $this->company->id, ['moduleKey' => 'sales'])->getFile()->getPathname());
        $purchaseRows = $this->readXlsx($export->operations('xlsx', $this->company->id, ['moduleKey' => 'purchases'])->getFile()->getPathname());
        $shiftRows = $this->readXlsx($export->shifts('xlsx', (string) $this->branch->id, [(string) $this->branch->id])->getFile()->getPathname());

        $this->assertSame('115.00', (string) $salesRows[1][4]);
        $this->assertSame('100.00', (string) $salesRows[1][12]);
        $this->assertSame('15.00', (string) $salesRows[1][13]);
        $this->assertSame('XT41-SRC-SALE-01', (string) $salesRows[1][14]);

        $creditRow = collect(array_slice($purchaseRows, 1))->first(fn ($r) => $r[0] === $creditOp->public_id);
        $this->assertNotNull($creditRow);
        $this->assertSame('MATCH', $creditRow[19]);
        $this->assertSame('-5000', (string) $creditRow[18]);

        $this->assertSame('115.00', (string) $shiftRows[1][7]);
        $this->assertSame((string) $shift->id, (string) $shiftRows[1][11]);

        file_put_contents($this->outputDirectory.DIRECTORY_SEPARATOR.'xt41-integrated-day-summary.json', json_encode([
            'test' => 'XT-41 integrated synthetic operational day',
            'erp_batches_created' => $batchRes['count'],
            'operations_erp_posted' => Operation::where('erp_posted', true)->count(),
            'sales_gross_sar' => $salesRows[1][4],
            'sales_net_sar' => $salesRows[1][12],
            'sales_vat_sar' => $salesRows[1][13],
            'credit_note_match_status' => $creditRow[19],
            'shift_sales_sar' => $shiftRows[1][7],
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL);
    }

    /** @param array<int, float> $values */
    private function latencyStats(array $values): array
    {
        sort($values);
        $count = count($values);
        $p50 = $values[(int) floor(($count - 1) * 0.50)];
        $p95 = $values[(int) ceil($count * 0.95) - 1];
        $max = $values[$count - 1];

        return ['p50' => $p50, 'p95' => $p95, 'max' => $max, 'samples' => $values];
    }

    private function makeOperation(string $module, int $amount, string $status, array $overrides = []): Operation
    {
        return Operation::create(array_merge([
            'public_id' => strtoupper(Str::random(12)),
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'module_key' => $module,
            'amount' => $amount,
            'match' => 'exact',
            'status' => $status,
            'erp_posted' => false,
            'operation_date' => '2026-12-14 12:00:00',
        ], $overrides));
    }

    private function makeUser(string $prefix, string $role): AsabUser
    {
        $user = AsabUser::create([
            'company_id' => $this->company->id,
            'name' => $role,
            'email' => $prefix.'-'.Str::uuid().'@erp.test',
            'password' => 'synthetic-test-password',
            'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $user->id, 'role_key' => $role, 'scope' => 'all', 'branch_ids' => []]);
        CompanyUser::create([
            'user_id' => $user->id,
            'company_id' => $this->company->id,
            'role_key' => $role,
            'status' => 'active',
        ]);

        return $user;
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
}
