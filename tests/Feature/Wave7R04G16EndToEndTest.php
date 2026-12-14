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
 * R04 / G16 local synthetic verification for XT-38 (403/422/connector failure/recovery)
 * and XT-41 (end-to-end 6-workflow cycle from pending/open through review, final-approval,
 * ERP batch export, and XLSX reconciliation).
 */
class Wave7R04G16EndToEndTest extends TestCase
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

        $this->outputDirectory = (string) (getenv('WAVE7_TEST_OUTPUT_DIR') ?: storage_path('framework/testing/r04_g16'));
        if (! is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0775, true);
        }

        $this->company = AsabCompany::create(['name' => 'R04 G16 Co', 'plan' => 'Professional', 'status' => 'active']);
        $brand = AsabBrand::create(['company_id' => $this->company->id, 'name' => 'R04 G16 Brand', 'status' => 'active']);
        $this->branch = Branch::factory()->create(['asab_brand_id' => $brand->id, 'asab_company_id' => $this->company->id]);
        $this->head = $this->makeUser('head-r04', 'head');
        $this->accountant = $this->makeUser('acc-r04', 'accountant');
    }

    public function test_xt38_handles_403_422_connector_failure_and_idempotent_recovery(): void
    {
        $op = $this->makeOperation('sales', 11500, Operation::STATUS_FINAL);

        // 403 unauthorized role
        $this->actingAs($this->accountant, 'sanctum')
            ->postJson('/api/v1/erp/batches', ['operationIds' => [$op->id]])
            ->assertStatus(403);
        $this->assertSame(0, ErpBatch::count());

        // 422 ineligible / nonexistent operation
        $this->actingAs($this->head, 'sanctum')
            ->postJson('/api/v1/erp/batches', ['operationIds' => ['00000000-0000-0000-0000-000000000000']])
            ->assertStatus(422);
        $this->assertSame(0, ErpBatch::count());

        // Simulated connector/server failure (force_fail) -> batch is failed, op not posted
        config()->set('asab.erp.force_fail', ['sales']);
        $failedRes = $this->actingAs($this->head, 'sanctum')
            ->withHeaders(['Idempotency-Key' => 'r04-xt38-fail-key'])
            ->postJson('/api/v1/erp/batches', ['operationIds' => [$op->id]])
            ->assertCreated()
            ->json();

        $batchId = $failedRes['batches'][0]['batchId'];
        $this->assertSame('failed', $failedRes['batches'][0]['status']);
        $this->assertFalse((bool) $op->fresh()->erp_posted);
        $this->assertSame(0, ApprovalStep::where('stage_id', 'erp')->count());

        // Recover via retry with a new key after outage clears, then replay same retry key (response drop)
        config()->set('asab.erp.force_fail', false);
        $retryHeaders = ['Idempotency-Key' => 'r04-xt38-retry-key'];
        $firstRetry = $this->actingAs($this->head, 'sanctum')
            ->withHeaders($retryHeaders)
            ->postJson('/api/v1/erp/batches/'.$batchId.'/retry')
            ->assertOk()
            ->json();
        $secondRetry = $this->actingAs($this->head, 'sanctum')
            ->withHeaders($retryHeaders)
            ->postJson('/api/v1/erp/batches/'.$batchId.'/retry')
            ->assertOk()
            ->json();

        $this->assertSame('exported', $firstRetry['status']);
        $this->assertSame($firstRetry['batchId'], $secondRetry['batchId']);
        $this->assertTrue((bool) $op->fresh()->erp_posted);
        $this->assertSame(1, ApprovalStep::where('stage_id', 'erp')->count());
    }

    public function test_xt41_end_to_end_six_workflows_from_pending_to_erp_and_xlsx(): void
    {
        // 1. Create 5 operations in STATUS_PENDING (sales, expenses, purchases, inventory, waste)
        $sale = $this->makeOperation('sales', 11500, Operation::STATUS_FINAL, [
            'source_id' => 'R04-XT41-SALE-01',
            'payload' => [
                'grossHalalas' => 11500,
                'netHalalas' => 10000,
                'vatHalalas' => 1500,
            ],
        ]);
        $expense = $this->makeOperation('expenses', 1250, Operation::STATUS_FINAL, [
            'source_id' => 'R04-XT41-EXP-01',
            'payload' => ['vendor' => 'R04 Vendor', 'invNum' => 'R04-INV-01', 'verified' => true],
        ]);
        $purchase = $this->makeOperation('purchases', 6000, Operation::STATUS_PENDING, [
            'source_id' => 'R04-XT41-PO-01',
            'payload' => ['items' => [['sku' => 'R04-P1', 'name' => 'Flour', 'qty' => 3, 'unitCostHalalas' => 2000]]],
        ]);
        $inventory = $this->makeOperation('inventory', 0, Operation::STATUS_PENDING, [
            'source_id' => 'R04-XT41-INV-01',
            'payload' => ['items' => [['sku' => 'R04-STK-1', 'name' => 'Sugar', 'category' => 'stock', 'unit' => 'kg', 'expectedQty' => 10, 'actualQty' => 8, 'unitPriceHalalas' => 500]]],
        ]);
        $waste = $this->makeOperation('waste', 7550, Operation::STATUS_PENDING, [
            'source_id' => 'R04-XT41-WASTE-01',
            'payload' => ['products' => [['sku' => 'R04-W1', 'name' => 'Milk', 'classification' => 'expired', 'qty' => 3, 'value' => 7550, 'responsibility' => 'branch']]],
        ]);

        // Drive pending dashboard-reviewable operations through Accountant approve -> Head final-approve via real API routes
        foreach ([$purchase, $inventory, $waste] as $op) {
            $this->actingAs($this->accountant, 'sanctum')
                ->postJson('/api/v1/company/me/operations/'.$op->id.'/approve')
                ->assertOk();
            $this->assertSame(Operation::STATUS_APPROVED, $op->fresh()->status);

            $this->actingAs($this->head, 'sanctum')
                ->postJson('/api/v1/company/me/operations/'.$op->id.'/final-approve')
                ->assertOk();
            $this->assertSame(Operation::STATUS_FINAL, $op->fresh()->status);
        }

        // 2. Purchase Return credit note through DirectPurchaseReturnService::queueForErp
        $po = PurchaseOrder::create([
            'order_number' => 'R04-XT41-PO-01',
            'order_type' => 'direct_supplier',
            'status' => 'closed',
            'branch_id' => $this->branch->id,
            'requested_by' => $this->head->id,
            'sourceable_type' => 'synthetic_r04_xt41',
            'sourceable_id' => (string) Str::uuid(),
            'subtotal' => 50,
            'tax_amount' => 0,
            'total_amount' => 50,
        ]);
        $ret = ReturnOrder::create([
            'return_number' => 'R04-XT41-RET-01',
            'purchase_order_id' => $po->id,
            'branch_id' => $this->branch->id,
            'created_by' => $this->head->id,
            'return_date' => '2026-12-13',
            'status' => 'closed',
            'required_action' => 'credit_future_order',
            'total_return_amount' => 50,
        ]);
        $retItem = ReturnOrderItem::create([
            'return_order_id' => $ret->id,
            'item_name' => 'R04 Returned Flour',
            'return_quantity' => 2,
            'unit_of_measurement' => 'piece',
            'quality_reason' => 'normal',
            'unit_price' => 25,
            'return_amount' => 50,
        ]);
        app(DirectPurchaseReturnService::class)->queueForErp($ret, $this->head, [
            'total_halalas' => 5000,
            'document_type' => 'credit_note',
            'document_ref' => 'R04-XT41-CN-01',
            'approval_ids' => [],
            'line_halalas' => [$retItem->id => 5000],
        ]);
        $creditOp = Operation::where('source_module', 'purchase_return')->where('source_id', $ret->id)->firstOrFail();

        // 3. Shift lifecycle: open -> close matching 11500 sales
        $shift = Shift::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'role' => Shift::ROLE_CASHIER,
            'shift_type' => 'R04 cashier shift',
            'started_at' => '2026-12-14 08:00:00',
            'status' => 'open',
            'orders_count' => 0,
            'sales_amount' => 0,
            'cash_expected' => 0,
            'cash_actual' => 0,
            'variance' => 0,
        ]);
        $shift->update([
            'ended_at' => '2026-12-14 16:00:00',
            'status' => 'closed',
            'orders_count' => 1,
            'sales_amount' => 11500,
            'cash_expected' => 11500,
            'cash_actual' => 11500,
            'variance' => 0,
        ]);

        // 4. Export all 6 operations to ERP batches (purchase & creditOp export in sequential batches when sharing a day)
        $batchResponse = $this->actingAs($this->head, 'sanctum')
            ->postJson('/api/v1/erp/batches', [
                'operationIds' => [$sale->id, $expense->id, $purchase->id, $inventory->id, $waste->id],
            ]);
        $this->assertSame(201, $batchResponse->getStatusCode(), (string) $batchResponse->getContent());
        $batchRes = $batchResponse->json();

        $creditBatchResponse = $this->actingAs($this->head, 'sanctum')
            ->postJson('/api/v1/erp/batches', [
                'operationIds' => [$creditOp->id],
            ]);
        $this->assertSame(201, $creditBatchResponse->getStatusCode(), (string) $creditBatchResponse->getContent());
        $creditBatchRes = $creditBatchResponse->json();

        $this->assertSame(6, $batchRes['count'] + $creditBatchRes['count']);
        $this->assertSame(6, Operation::where('erp_posted', true)->count());

        // 5. Generate XLSX exports across all families & reconcile
        $export = app(ExportService::class);
        $salesRows = $this->readXlsx($export->operations('xlsx', $this->company->id, ['moduleKey' => 'sales'])->getFile()->getPathname());
        $expenseRows = $this->readXlsx($export->operations('xlsx', $this->company->id, ['moduleKey' => 'expenses'])->getFile()->getPathname());
        $purchaseRows = $this->readXlsx($export->operations('xlsx', $this->company->id, ['moduleKey' => 'purchases'])->getFile()->getPathname());
        $inventoryRows = $this->readXlsx($export->inventory('xlsx', $this->company->id, [])->getFile()->getPathname());
        $wasteRows = $this->readXlsx($export->waste('xlsx', (string) $this->branch->id, [(string) $this->branch->id])->getFile()->getPathname());
        $shiftRows = $this->readXlsx($export->shifts('xlsx', (string) $this->branch->id, [(string) $this->branch->id])->getFile()->getPathname());

        $this->assertSame('115.00', (string) $salesRows[1][4]);
        $this->assertSame('100.00', (string) $salesRows[1][12]);
        $this->assertSame('15.00', (string) $salesRows[1][13]);
        $this->assertSame('R04-XT41-SALE-01', (string) $salesRows[1][14]);
        $this->assertSame('12.50', (string) $expenseRows[1][4]);
        $this->assertSame('R04-XT41-EXP-01', (string) $expenseRows[1][16]);

        $creditRow = collect(array_slice($purchaseRows, 1))->first(fn ($r) => $r[0] === $creditOp->public_id);
        $this->assertNotNull($creditRow);
        $this->assertSame('MATCH', $creditRow[19]);
        $this->assertSame('-5000', (string) $creditRow[18]);
        $this->assertSame('R04-XT41-INV-01', (string) $inventoryRows[1][12]);
        $this->assertSame('R04-XT41-WASTE-01', (string) $wasteRows[1][8]);
        $this->assertSame('115.00', (string) $shiftRows[1][7]);
        $this->assertSame((string) $shift->id, (string) $shiftRows[1][11]);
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
        CompanyUser::create(['user_id' => $user->id, 'company_id' => $this->company->id, 'role_key' => $role, 'status' => 'active']);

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
