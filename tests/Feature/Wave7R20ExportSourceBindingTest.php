<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\Operation;
use Modules\Admin\Services\ExportService;
use Modules\Branch\Models\Branch;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Models\ReturnOrder;
use Modules\Purchase\Models\ReturnOrderItem;
use Modules\Purchase\Services\DirectPurchaseReturnService;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class Wave7R20ExportSourceBindingTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $companyA;

    private AsabCompany $companyB;

    private Branch $branchA1;

    private Branch $branchA2;

    private Branch $branchB1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->companyA = AsabCompany::create(['name' => 'R20 Company A', 'plan' => 'Professional', 'status' => 'active']);
        $brandA = AsabBrand::create(['company_id' => $this->companyA->id, 'name' => 'R20 Brand A', 'status' => 'active']);
        $this->branchA1 = Branch::factory()->create(['asab_brand_id' => $brandA->id, 'asab_company_id' => $this->companyA->id]);
        $this->branchA2 = Branch::factory()->create(['asab_brand_id' => $brandA->id, 'asab_company_id' => $this->companyA->id]);

        $this->companyB = AsabCompany::create(['name' => 'R20 Company B', 'plan' => 'Professional', 'status' => 'active']);
        $brandB = AsabBrand::create(['company_id' => $this->companyB->id, 'name' => 'R20 Brand B', 'status' => 'active']);
        $this->branchB1 = Branch::factory()->create(['asab_brand_id' => $brandB->id, 'asab_company_id' => $this->companyB->id]);
    }

    public function test_r20_credit_line_must_bind_to_parent_return_order_branch_and_company(): void
    {
        $actorA = AsabUser::create([
            'company_id' => $this->companyA->id,
            'name' => 'R20 Actor A',
            'email' => 'r20-actor-a@example.test',
            'password' => 'synthetic-test-password',
            'status' => 'active',
        ]);
        $actorB = AsabUser::create([
            'company_id' => $this->companyB->id,
            'name' => 'R20 Actor B',
            'email' => 'r20-actor-b@example.test',
            'password' => 'synthetic-test-password',
            'status' => 'active',
        ]);

        [$returnA1, $itemA1] = $this->createReturnWithItem($this->branchA1, $actorA, 'R20-RET-A1', 'Valid Item A1', 50);
        [$returnA2, $itemA2] = $this->createReturnWithItem($this->branchA2, $actorA, 'R20-RET-A2', 'Same-Company Wrong-Parent Item A2', 50);
        [$returnB1, $itemB1] = $this->createReturnWithItem($this->branchB1, $actorB, 'R20-RET-B1', 'Foreign-Company Secret Item B1', 50);

        $service = app(DirectPurchaseReturnService::class);
        $service->queueForErp($returnA1, $actorA, [
            'total_halalas' => 5000,
            'document_type' => 'credit_note',
            'document_ref' => 'R20-CN-A1',
            'approval_ids' => [],
            'line_halalas' => [$itemA1->id => 5000],
        ]);
        $service->queueForErp($returnB1, $actorB, [
            'total_halalas' => 5000,
            'document_type' => 'credit_note',
            'document_ref' => 'R20-CN-B1',
            'approval_ids' => [],
            'line_halalas' => [$itemB1->id => 5000],
        ]);

        $opA = Operation::query()->where('source_module', 'purchase_return')->where('source_id', $returnA1->id)->firstOrFail();

        // Inject two mismatched line IDs (same company/different return+branch, and foreign company)
        // with the exact same 5000 halalas value to verify neither gets MATCH nor discloses item data.
        $payload = $opA->payload;
        $payload['supplierCreditLineHalalas'][$itemA2->id] = 5000;
        $payload['supplierCreditLineHalalas'][$itemB1->id] = 5000;
        $opA->payload = $payload;
        $opA->save();

        // Also create a credit-note operation with null source_id referencing $itemA1->id
        $opNullSource = Operation::create([
            'public_id' => 'R20-NULL-SRC',
            'company_id' => $this->companyA->id,
            'branch_id' => $this->branchA1->id,
            'module_key' => 'purchases',
            'source_module' => 'purchase_return',
            'source_id' => null,
            'payload' => [
                'documentType' => 'credit_note',
                'documentRef' => 'R20-CN-NULL',
                'supplierCreditLineHalalas' => [$itemA1->id => 5000],
            ],
            'amount' => -5000,
            'match' => 'exact',
            'status' => Operation::STATUS_FINAL,
            'erp_posted' => false,
            'operation_date' => '2026-12-14 12:00:00',
        ]);

        $exportService = app(ExportService::class);
        $responseA = $exportService->operations('xlsx', $this->companyA->id, ['moduleKey' => 'purchases']);
        $rowsA = $this->readXlsxRows($responseA->getFile()->getPathname());

        $dataA = collect(array_slice($rowsA, 1));
        $opARows = $dataA->filter(fn ($row) => $row[0] === $opA->public_id)->keyBy(12);

        $this->assertCount(3, $opARows);

        // 1. Valid bound line
        $validRow = $opARows->get($itemA1->id);
        $this->assertNotNull($validRow);
        $this->assertSame('MATCH', $validRow[19]);
        $this->assertSame('Valid Item A1', $validRow[13]);
        $this->assertSame('5000', (string) $validRow[17]);
        $this->assertSame('-5000', (string) $validRow[18]);

        // 2. Wrong parent / branch in same company -> must NOT MATCH and must NOT disclose item name
        $wrongParentRow = $opARows->get($itemA2->id);
        $this->assertNotNull($wrongParentRow);
        $this->assertSame('SOURCE_LINE_MISSING', $wrongParentRow[19]);
        $this->assertSame('بيانات بند المصدر مفقودة', $wrongParentRow[13]);
        $this->assertSame('—', $wrongParentRow[17]);

        // 3. Foreign company return item -> must NOT MATCH and must NOT disclose foreign item name
        $foreignRow = $opARows->get($itemB1->id);
        $this->assertNotNull($foreignRow);
        $this->assertSame('SOURCE_LINE_MISSING', $foreignRow[19]);
        $this->assertSame('بيانات بند المصدر مفقودة', $foreignRow[13]);
        $this->assertSame('—', $foreignRow[17]);

        // 4. Null source_id -> must NOT MATCH
        $nullSourceRows = $dataA->filter(fn ($row) => $row[0] === $opNullSource->public_id)->values();
        $this->assertCount(1, $nullSourceRows);
        $this->assertSame('SOURCE_LINE_MISSING', $nullSourceRows[0][19]);
        $this->assertSame('بيانات بند المصدر مفقودة', $nullSourceRows[0][13]);

        // 5. Company isolation: Company B's operation must not appear in Company A's export
        $opB = Operation::query()->where('source_module', 'purchase_return')->where('source_id', $returnB1->id)->firstOrFail();
        $this->assertFalse($dataA->contains(fn ($row) => $row[0] === $opB->public_id));
    }

    /** @return array{0: ReturnOrder, 1: ReturnOrderItem} */
    private function createReturnWithItem(Branch $branch, AsabUser $actor, string $returnNumber, string $itemName, float $amount): array
    {
        $po = PurchaseOrder::create([
            'order_number' => 'PO-'.$returnNumber,
            'order_type' => 'direct_supplier',
            'status' => 'closed',
            'branch_id' => $branch->id,
            'requested_by' => $actor->id,
            'sourceable_type' => 'synthetic_r20',
            'sourceable_id' => (string) Str::uuid(),
            'subtotal' => $amount,
            'tax_amount' => 0,
            'total_amount' => $amount,
        ]);

        $return = ReturnOrder::create([
            'return_number' => $returnNumber,
            'purchase_order_id' => $po->id,
            'branch_id' => $branch->id,
            'created_by' => $actor->id,
            'return_date' => '2026-12-14',
            'status' => 'closed',
            'required_action' => 'credit_future_order',
            'total_return_amount' => $amount,
        ]);

        $item = ReturnOrderItem::create([
            'return_order_id' => $return->id,
            'item_name' => $itemName,
            'return_quantity' => 2,
            'unit_of_measurement' => 'piece',
            'quality_reason' => 'normal',
            'unit_price' => $amount / 2,
            'return_amount' => $amount,
        ]);

        return [$return, $item];
    }

    /** @return array<int, array<int, mixed>> */
    private function readXlsxRows(string $path): array
    {
        $book = IOFactory::load($path);
        try {
            return $book->getActiveSheet()->toArray(null, true, false, false);
        } finally {
            $book->disconnectWorksheets();
        }
    }
}
