<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\Operation;
use Modules\Admin\Models\Shift;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Services\ExportService;
use Modules\Branch\Models\Branch;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Models\ReturnOrder;
use Modules\Purchase\Models\ReturnOrderItem;
use Modules\Purchase\Services\DirectPurchaseReturnService;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * R18 synthetic source-to-workbook checks for the published financial/stock exports.
 * Inputs are explicit synthetic source rows; no revenue/control classification or
 * V06 evidence is inferred by this fixture.
 */
class Wave7R18FinancialExportFamiliesTest extends LaravelTestCase
{
    use RefreshDatabase;

    public function createApplication()
    {
        $app = require __DIR__.'/../../bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();

        return $app;
    }

    private AsabCompany $company;

    private Branch $branch;

    private string $outputDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->outputDirectory = (string) (getenv('WAVE7_TEST_OUTPUT_DIR') ?: getenv('WAVE7_R02_AGENT1_OUTPUT_DIR'));
        $this->assertNotSame('', $this->outputDirectory, 'Evidence output must use a dedicated TESTENV path.');
        if (! is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0775, true);
        }

        $this->company = AsabCompany::create(['name' => 'R18 Synthetic Co', 'plan' => 'Professional', 'status' => 'active']);
        $brand = AsabBrand::create(['company_id' => $this->company->id, 'name' => 'R18 Synthetic brand', 'status' => 'active']);
        $this->branch = Branch::factory()->create([
            'asab_brand_id' => $brand->id,
            'asab_company_id' => $this->company->id,
        ]);
    }

    public function test_operations_inventory_and_waste_workbooks_match_synthetic_source_rows(): void
    {
        $sale = $this->operation('R18-SYN-SALE-115', 'sales', 11500, [
            'syntheticSourceId' => 'R18-SRC-SALE-01',
            'eventId' => 'R18-EVENT-01',
            'quantity' => 1,
            'grossHalalas' => 11500,
            'netHalalas' => 10000,
            'vatHalalas' => 1500,
        ]);
        $expense = $this->operation('R18-SYN-EXP-1250', 'expenses', 1250, [
            'syntheticSourceId' => 'R18-SRC-EXP-01',
            'vendor' => 'R18 Synthetic Vendor',
            'invNum' => 'R18-EXP-INV-01',
            'verified' => true,
            'invoices' => [['invNum' => 'R18-EXP-INV-01', 'amount' => 1250]],
        ]);
        $standardPurchase = $this->operation('R18-SYN-PURCHASE-60', 'purchases', 6000, [
            'syntheticSourceId' => 'R18-SRC-PURCHASE-01',
            'items' => [['sku' => 'R18-SKU-P', 'name' => 'Synthetic purchase item', 'qty' => 3, 'unitCostHalalas' => 2000]],
        ]);
        $purchaseReturn = $this->createCreditNoteOperationThroughProductionProjection();
        $shift = Shift::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'role' => Shift::ROLE_CASHIER,
            'shift_type' => 'R18 synthetic till close',
            'started_at' => '2026-12-14 08:00:00',
            'ended_at' => '2026-12-14 16:00:00',
            'status' => 'closed',
            'orders_count' => 1,
            'sales_amount' => 11500,
            'cash_expected' => 4000,
            'cash_actual' => 4000,
            'variance' => 0,
        ]);
        $inventory = $this->operation('R18-SYN-STOCK-COUNT', 'inventory', 0, [
            'syntheticSourceId' => 'R18-SRC-STOCK-01',
            'items' => [
                ['sku' => 'R18-SKU-A', 'name' => 'Synthetic Item A', 'category' => 'stock', 'unit' => 'ea', 'expectedQty' => 20, 'actualQty' => 17, 'unitPriceHalalas' => 250],
                ['sku' => 'R18-SKU-B', 'name' => 'Synthetic Item B', 'category' => 'stock', 'unit' => 'ea', 'expectedQty' => 4, 'actualQty' => 6, 'unitPriceHalalas' => 250],
            ],
        ]);
        $waste = $this->operation('R18-SYN-WASTE-75', 'waste', 7500, [
            'syntheticSourceId' => 'R18-SRC-WASTE-01',
            'products' => [
                ['sku' => 'R18-SKU-C', 'name' => 'Synthetic Waste Item', 'classification' => 'damaged', 'qty' => 3, 'value' => 7550, 'responsibility' => 'synthetic-test'],
            ],
        ]);

        $service = app(ExportService::class);
        $salesRows = $this->openExport($service->operations('xlsx', $this->company->id, ['moduleKey' => 'sales']), 'r18-sales.xlsx');
        $expenseRows = $this->openExport($service->operations('xlsx', $this->company->id, ['moduleKey' => 'expenses']), 'r18-expenses.xlsx');
        $purchaseRows = $this->openExport($service->operations('xlsx', $this->company->id, ['moduleKey' => 'purchases']), 'r18-purchases-returns.xlsx');
        $inventoryRows = $this->openExport($service->inventory('xlsx', $this->company->id, []), 'r18-inventory-variance.xlsx');
        $wasteRows = $this->openExport($service->waste('xlsx', null), 'r18-waste.xlsx');
        $shiftRows = $this->openExport($service->shifts('xlsx', (string) $this->branch->id, [(string) $this->branch->id]), 'r18-shifts-control.xlsx');

        $this->assertCount(2, $salesRows, 'Sales export must have one heading and one source operation.');
        $this->assertSame($sale->public_id, $salesRows[1][0]);
        $this->assertSame('sales', $salesRows[1][3]);
        $this->assertSame('115.00', (string) $salesRows[1][4]);
        $this->assertSame('2026-12-14', substr((string) $salesRows[1][8], 0, 10));
        $this->assertSame('100.00', (string) $salesRows[1][12]);
        $this->assertSame('15.00', (string) $salesRows[1][13]);
        $this->assertSame('R18-SRC-SALE-01', (string) $salesRows[1][14]);

        $this->assertCount(2, $expenseRows, 'Expense export must have one heading and one source operation.');
        $this->assertSame($expense->public_id, $expenseRows[1][0]);
        $this->assertSame('expenses', $expenseRows[1][3]);
        $this->assertSame('12.50', (string) $expenseRows[1][4]);
        $this->assertSame('R18 Synthetic Vendor', $expenseRows[1][12]);
        $this->assertSame('R18-EXP-INV-01', $expenseRows[1][13]);
        $this->assertSame('نعم', $expenseRows[1][14]);
        $this->assertSame('R18-SRC-EXP-01', (string) $expenseRows[1][16]);

        $purchaseHeadings = $purchaseRows[0];
        $this->assertSame(['رقم الطلب', 'المورد', 'الفرع', 'الإجمالي (ر.س)', 'عدد الأصناف', 'حالة الاعتماد', 'حالة الإرسال', 'حالة دفعة التصدير في ASSAB', 'معرّف دفعة ASSAB'], array_slice($purchaseHeadings, 0, 9));
        $this->assertSame('معرّف المصدر', $purchaseHeadings[9], 'New reconciliation columns must append after the stable legacy 9-column prefix.');
        $purchaseDataRows = collect(array_slice($purchaseRows, 1));
        $standardRow = $purchaseDataRows->first(fn ($row) => $row[0] === $standardPurchase->public_id);
        $this->assertNotNull($standardRow, 'Existing standard purchase export row must remain present.');
        $this->assertSame($standardPurchase->public_id, $standardRow[0]);
        $this->assertSame('—', $standardRow[1]);
        $this->assertSame($this->branch->name, $standardRow[2]);
        $this->assertSame('60.00', (string) $standardRow[3]);
        $this->assertSame('1', (string) $standardRow[4]);
        $this->assertSame(Operation::STATUS_FINAL, $standardRow[5]);
        $this->assertSame('لم يُرسل', $standardRow[6]);
        $this->assertSame('لا توجد دفعة تصدير مسجلة', $standardRow[7]);
        $this->assertSame('—', $standardRow[8]);

        $creditRows = $purchaseDataRows->filter(fn ($row) => $row[0] === $purchaseReturn->public_id)->values();
        $this->assertCount(2, $creditRows, 'A two-line credit note must export as two detail rows.');
        $this->assertSame('-50.00', (string) $creditRows[0][3], 'Signed credit-note total must remain negative and appear once.');
        $this->assertSame('0.00', (string) $creditRows[1][3], 'Continuation rows must not duplicate the operation total.');
        $this->assertSame('2', (string) $creditRows[0][4]);
        $this->assertSame('0', (string) $creditRows[1][4]);
        $this->assertSame(-5000, (int) $purchaseReturn->amount);
        $this->assertSame(-5000, (int) collect($creditRows)->sum(fn ($row) => round((float) $row[3] * 100)));

        $sourceIdColumn = array_search('معرّف المصدر', $purchaseHeadings, true);
        $documentTypeColumn = array_search('نوع المستند', $purchaseHeadings, true);
        $documentReferenceColumn = array_search('مرجع المستند', $purchaseHeadings, true);
        $sourceLineIdColumn = array_search('معرّف بند المصدر', $purchaseHeadings, true);
        $itemNameColumn = array_search('الصنف', $purchaseHeadings, true);
        $unitColumn = array_search('الوحدة', $purchaseHeadings, true);
        $quantityColumn = array_search('الكمية', $purchaseHeadings, true);
        $unitCostColumn = array_search('تكلفة الوحدة (هللة)', $purchaseHeadings, true);
        $signedLineAmountColumn = array_search('قيمة البند الموقعة (هللة)', $purchaseHeadings, true);
        foreach ([$sourceIdColumn, $documentTypeColumn, $documentReferenceColumn, $sourceLineIdColumn, $itemNameColumn, $unitColumn, $quantityColumn, $unitCostColumn, $signedLineAmountColumn] as $column) {
            $this->assertNotFalse($column, 'Creditor export must include its source and financial detail columns.');
        }
        $creditLines = data_get($purchaseReturn->payload, 'supplierCreditLineHalalas', []);
        $creditRowsBySourceLine = $creditRows->keyBy($sourceLineIdColumn);
        foreach ($creditLines as $creditLineId => $positiveHalalas) {
            $row = $creditRowsBySourceLine->get((string) $creditLineId);
            $this->assertNotNull($row, "Credit line {$creditLineId} must be present in the XLSX.");
            $this->assertSame($purchaseReturn->source_id, $row[$sourceIdColumn]);
            $this->assertSame('credit_note', $row[$documentTypeColumn]);
            $this->assertSame('R18-SYN-CN-01', $row[$documentReferenceColumn]);
            $this->assertSame($creditLineId, $row[$sourceLineIdColumn]);
            $this->assertSame('piece', $row[$unitColumn]);
            $this->assertSame(-abs((int) $positiveHalalas), (int) $row[$signedLineAmountColumn]);
            $this->assertSame('MATCH', $row[array_search('حالة مطابقة تفاصيل المصدر', $purchaseHeadings, true)]);
        }
        $firstCreditRow = $creditRowsBySourceLine->get((string) array_key_first($creditLines));
        $this->assertSame('R18 Synthetic return item', $firstCreditRow[$itemNameColumn]);
        $this->assertSame('2.000', (string) $firstCreditRow[$quantityColumn]);
        $this->assertSame(2000, (int) $firstCreditRow[$unitCostColumn]);
        $this->assertSame(4000, (int) $firstCreditRow[array_search('قيمة المرتجع المصدر (هللة)', $purchaseHeadings, true)]);

        $this->assertCount(3, $inventoryRows, 'Inventory export must contain the heading and both source count lines.');
        $this->assertSame('Synthetic Item A', $inventoryRows[1][1]);
        $this->assertSame(20.0, (float) $inventoryRows[1][4]);
        $this->assertSame(17.0, (float) $inventoryRows[1][5]);
        $this->assertSame(3.0, (float) $inventoryRows[1][6]);
        $this->assertSame('7.50', (string) $inventoryRows[1][8]);
        $this->assertSame($inventory->public_id, (string) $inventoryRows[1][11]);
        $this->assertSame('R18-SRC-STOCK-01', (string) $inventoryRows[1][12]);
        $this->assertSame('R18-SKU-A', (string) $inventoryRows[1][13]);
        $this->assertSame('Synthetic Item B', $inventoryRows[2][1]);
        $this->assertSame(-2.0, (float) $inventoryRows[2][6]);
        $this->assertSame('5.00', (string) $inventoryRows[2][8], 'Variance value is absolute quantity × unit cost.');
        $this->assertSame('R18-SKU-B', (string) $inventoryRows[2][13]);

        $this->assertCount(2, $wasteRows, 'Waste export must contain the heading and one product source row.');
        $this->assertSame($waste->public_id, $wasteRows[1][0]);
        $this->assertSame('Synthetic Waste Item', $wasteRows[1][3]);
        $this->assertSame('3', (string) $wasteRows[1][5]);
        $this->assertSame('75.50', (string) $wasteRows[1][6]);
        $this->assertSame('R18-SRC-WASTE-01', (string) $wasteRows[1][8]);
        $this->assertSame('R18-SKU-C', (string) $wasteRows[1][9]);

        $this->assertCount(2, $shiftRows, 'Closed till export must have a heading and one cashier shift.');
        $this->assertSame('1', (string) $shiftRows[1][6]);
        $this->assertSame('115.00', (string) $shiftRows[1][7]);
        $this->assertSame('40.00', (string) $shiftRows[1][8]);
        $this->assertSame((string) $shift->id, (string) $shiftRows[1][11]);

        $reconciliationPath = $this->writeReconciliation($sale, $expense, $purchaseReturn, $shift, $inventory, $waste, $salesRows[1], $expenseRows[1], $creditRows[0], $shiftRows[1], $inventoryRows, $wasteRows[1]);
        $this->assertReconciliationWorkbookIsExplicit($reconciliationPath);

        // A credit line whose source return item has disappeared must remain
        // visible as an explicit exception; it must never look like a matched
        // zero or an empty reconciliation cell.
        $payloadWithMissingLine = $purchaseReturn->payload;
        $payloadWithMissingLine['supplierCreditLineHalalas']['R18-SYN-MISSING-SOURCE-LINE'] = 125;
        $purchaseReturn->payload = $payloadWithMissingLine;
        $purchaseReturn->save();
        $missingSourceRows = $this->openExport(
            $service->operations('xlsx', $this->company->id, ['moduleKey' => 'purchases']),
            'r18-purchases-missing-source.xlsx'
        );
        $missingSourceRow = collect(array_slice($missingSourceRows, 1))
            ->first(fn ($row) => $row[0] === $purchaseReturn->public_id && $row[12] === 'R18-SYN-MISSING-SOURCE-LINE');
        $this->assertNotNull($missingSourceRow, 'Unmatched credit detail must remain visible in the workbook.');
        $this->assertSame('SOURCE_LINE_MISSING', $missingSourceRow[19], 'Missing source details must carry an explicit exception status.');
        $this->assertSame('—', $missingSourceRow[15], 'Missing source quantity must be an explicit unavailable marker.');
        $this->recordAndAssertRuntimeSourceEquivalence();
    }

    private function operation(string $publicId, string $module, int $amount, array $payload): Operation
    {
        return Operation::create([
            'public_id' => $publicId,
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'module_key' => $module,
            'source_module' => 'synthetic_r18',
            'source_id' => $payload['syntheticSourceId'],
            'payload' => $payload,
            'amount' => $amount,
            'match' => 'exact',
            'origin' => 'synthetic-wave7-r02',
            'channel' => 'synthetic-fixture',
            'status' => Operation::STATUS_FINAL,
            'erp_posted' => false,
            'operation_date' => '2026-12-14 12:00:00',
        ]);
    }

    private function createCreditNoteOperationThroughProductionProjection(): Operation
    {
        $actor = AsabUser::create([
            'company_id' => $this->company->id,
            'name' => 'R18 synthetic actor',
            'email' => 'r18-synthetic-actor@example.test',
            'password' => 'synthetic-test-password',
            'status' => 'active',
        ]);
        $purchaseOrder = PurchaseOrder::create([
            'order_number' => 'R18-SYN-PO-01',
            'order_type' => 'direct_supplier',
            'status' => 'closed',
            'branch_id' => $this->branch->id,
            'requested_by' => $actor->id,
            'sourceable_type' => 'synthetic_r18',
            'sourceable_id' => (string) \Illuminate\Support\Str::uuid(),
            'subtotal' => 40,
            'tax_amount' => 0,
            'total_amount' => 40,
        ]);
        $return = ReturnOrder::create([
            'return_number' => 'R18-SYN-RETURN-01',
            'purchase_order_id' => $purchaseOrder->id,
            'branch_id' => $this->branch->id,
            'created_by' => $actor->id,
            'return_date' => '2026-12-14',
            'status' => 'closed',
            'required_action' => 'credit_future_order',
            'total_return_amount' => 50,
        ]);
        $returnItem = ReturnOrderItem::create([
            'return_order_id' => $return->id,
            'item_name' => 'R18 Synthetic return item',
            'return_quantity' => 2,
            'unit_of_measurement' => 'piece',
            'quality_reason' => 'normal',
            'unit_price' => 20,
            'return_amount' => 40,
        ]);
        $secondReturnItem = ReturnOrderItem::create([
            'return_order_id' => $return->id,
            'item_name' => 'R18 Synthetic return item B',
            'return_quantity' => 1,
            'unit_of_measurement' => 'piece',
            'quality_reason' => 'normal',
            'unit_price' => 10,
            'return_amount' => 10,
        ]);

        // Synthetic technical evidence only: this does not represent a human
        // approval, signed supplier document, or production financial decision.
        app(DirectPurchaseReturnService::class)->queueForErp($return, $actor, [
            'total_halalas' => 5000,
            'document_type' => 'credit_note',
            'document_ref' => 'R18-SYN-CN-01',
            'approval_ids' => [],
            'line_halalas' => [$returnItem->id => 4000, $secondReturnItem->id => 1000],
        ]);

        return Operation::query()->where('source_module', 'purchase_return')
            ->where('source_id', $return->id)->firstOrFail();
    }

    private function recordAndAssertRuntimeSourceEquivalence(): void
    {
        // The test runs with the repository's normal Composer autoloader by
        // default. Isolated candidate runners can select their own local path
        // through WAVE7_TEST_AUTOLOAD_PATH without changing the test contract.
        $projectRoot = realpath(base_path());
        $this->assertIsString($projectRoot, 'Application project root must resolve.');
        $prefix = rtrim($projectRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        $autoloadRelative = (string) (getenv('WAVE7_TEST_AUTOLOAD_PATH') ?: 'vendor/autoload.php');
        $autoloadPath = realpath(base_path($autoloadRelative));
        $this->assertIsString($autoloadPath, "Configured Composer autoload must exist: {$autoloadRelative}");
        $applicationDirectories = ['app', 'Modules', 'tests', 'database', 'bootstrap', 'config', 'routes'];
        $closure = [];
        foreach (get_included_files() as $included) {
            $real = realpath($included);
            if (! is_string($real)) {
                continue;
            }
            if (stripos($real, $prefix) !== 0) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($real, strlen($prefix)));
            $top = explode('/', $relative, 2)[0];
            if (! in_array($top, $applicationDirectories, true)) {
                continue;
            }
            $closure[$relative] = ['runtime_path' => $real, 'sha256' => strtoupper(hash_file('sha256', $real))];
        }

        $mustBeLoaded = [
            'Modules/Admin/app/Services/ExportService.php',
            'Modules/Admin/app/Models/Operation.php',
            'Modules/Admin/app/Models/Shift.php',
            'Modules/Admin/app/Models/Shift.php',
            'Modules/Admin/app/Models/AsabCompany.php',
            'Modules/Admin/app/Models/AsabBrand.php',
            'Modules/Branch/app/Models/Branch.php',
            'Modules/Purchase/app/Services/DirectPurchaseReturnService.php',
            'Modules/Purchase/app/Models/PurchaseOrder.php',
            'Modules/Purchase/app/Models/ReturnOrder.php',
            'Modules/Purchase/app/Models/ReturnOrderItem.php',
        ];
        foreach ($mustBeLoaded as $required) {
            $this->assertArrayHasKey($required, $closure, "Expected application source did not load from this project: {$required}");
            $this->assertStringStartsWith($prefix, $closure[$required]['runtime_path'], "Runtime source must load from this project: {$required}");
        }

        $path = $this->outputDirectory.DIRECTORY_SEPARATOR.'runtime-source-origin-financial.json';
        $this->assertNotFalse(file_put_contents($path, json_encode([
            'classification' => 'loaded application PHP sources came from this project root',
            'project_root' => $projectRoot,
            'runtime_vendor_target' => realpath(base_path('vendor')),
            'runtime_project_autoload' => $autoloadPath,
            'loaded_application_source_count' => count($closure),
            'sources' => $closure,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL));
    }

    /** @return array<int,array<int,mixed>> */
    private function openExport(\Symfony\Component\HttpFoundation\BinaryFileResponse $response, string $fileName): array
    {
        $path = $this->outputDirectory.DIRECTORY_SEPARATOR.$fileName;
        $this->assertTrue(copy($response->getFile()->getPathname(), $path), 'Generated XLSX should be preserved as R02 evidence.');
        $book = IOFactory::load($path);
        try {
            return $book->getActiveSheet()->toArray(null, true, false, false);
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private function writeReconciliation(
        Operation $sale,
        Operation $expense,
        Operation $purchaseReturn,
        Shift $shift,
        Operation $inventory,
        Operation $waste,
        array $salesExport,
        array $expenseExport,
        array $purchaseExport,
        array $shiftExport,
        array $inventoryExport,
        array $wasteExport,
    ): string {
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('XT34_Reconciliation');
        $sheet->fromArray([
            ['export_family', 'source_id', 'public_id', 'module', 'source_amount_halalas', 'export_amount_or_value', 'source_quantity', 'export_quantity', 'result', 'provenance'],
            ['sales', $sale->source_id, $sale->public_id, $salesExport[3], $sale->amount, $salesExport[4].' (net '.$salesExport[12].' + vat '.$salesExport[13].')', 1, 1, 'MATCH_EXPORTED_FIELDS_AND_SOURCE_ID', 'export includes public_id, source_id ('.$salesExport[14].'), gross, net, and VAT fields'],
            ['expenses', $expense->source_id, $expense->public_id, $expenseExport[3], $expense->amount, $expenseExport[4], 1, 1, 'MATCH_EXPORTED_FIELDS_AND_SOURCE_ID', 'public ID, source_id ('.$expenseExport[16].'), amount, vendor and invoice number match'],
            ['supplier_credit_note', $purchaseReturn->source_id, $purchaseReturn->public_id, 'purchases', $purchaseReturn->amount, $purchaseExport[3], 'source line 4000 halalas', $purchaseExport[12].' qty='.$purchaseExport[15].' unit_cost='.$purchaseExport[16].' signed_credit='.$purchaseExport[18], 'MATCH_CREDIT_LINE_SOURCE_AND_SIGN', 'production credit-note projection links ReturnOrderItem id and preserves source amount/quantity/unit cost plus negative export sign; approval remains synthetic'],
            ['shift_control', $shift->id, $shift->id, 'shifts', $shift->sales_amount, $shiftExport[7], $shift->orders_count, $shiftExport[6], 'MATCH_SHIFT_TOTAL_ONLY', 'shift workbook carries shift id ('.$shiftExport[11].') and aggregate sales but no sale event ID or revenue ledger classification'],
            ['inventory', $inventory->source_id, $inventory->public_id, 'inventory', 'per-item payload', json_encode(array_slice($inventoryExport, 1), JSON_UNESCAPED_UNICODE), '20/4', '20/4', 'MATCH_EXPORTED_FIELDS_AND_SOURCE_ID', 'workbook carries Operation ID, Source ID, SKU, quantity and variance values'],
            ['waste', $waste->source_id, $waste->public_id, 'waste', 'payload value 7550', $wasteExport[6], 3, $wasteExport[5], 'MATCH_EXPORTED_FIELDS_AND_SOURCE_ID', 'public operation ID, source_id ('.$wasteExport[8].'), SKU ('.$wasteExport[9].'), name, quantity and value match'],
            ['G26 actual revenue classification', 'not supplied', 'not established', 'not established', 'N/A', 'N/A', 'N/A', 'N/A', 'OPEN', 'this test does not create a POS/shift ledger or claim V06 provenance'],
            ['V06 source row-level workbook/IDs', 'not supplied in local evidence', 'not supplied', 'not supplied', 41426, 'aggregate only', 'N/A', 'N/A', 'OPEN', 'historical amount alone does not identify row signs or posting classification'],
            ['Accountant approval', 'not supplied', 'not supplied', 'N/A', 'N/A', 'N/A', 'N/A', 'N/A', 'OPEN', 'synthetic technical reconciliation is not a human financial sign-off'],
        ], null, 'A1', true);

        $path = $this->outputDirectory.DIRECTORY_SEPARATOR.'r18-financial-export-reconciliation.xlsx';
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return $path;
    }

    private function assertReconciliationWorkbookIsExplicit(string $path): void
    {
        $book = IOFactory::load($path);
        try {
            $rows = $book->getActiveSheet()->toArray(null, true, false, false);
            $this->assertCount(10, $rows);
            foreach (array_slice($rows, 1) as $row) {
                foreach ($row as $column => $value) {
                    $this->assertNotNull($value, "R18 reconciliation row {$row[0]} has a null cell at {$column}.");
                    $this->assertNotSame('', trim((string) $value), "R18 reconciliation row {$row[0]} has a blank cell at {$column}.");
                }
            }
            $indexed = collect(array_slice($rows, 1))->keyBy(0);
            $this->assertSame('MATCH_EXPORTED_FIELDS_AND_SOURCE_ID', $indexed['sales'][8]);
            $this->assertSame('MATCH_EXPORTED_FIELDS_AND_SOURCE_ID', $indexed['expenses'][8]);
            $this->assertSame('MATCH_CREDIT_LINE_SOURCE_AND_SIGN', $indexed['supplier_credit_note'][8]);
            $this->assertSame('MATCH_SHIFT_TOTAL_ONLY', $indexed['shift_control'][8]);
            $this->assertSame('MATCH_EXPORTED_FIELDS_AND_SOURCE_ID', $indexed['inventory'][8]);
            $this->assertSame('MATCH_EXPORTED_FIELDS_AND_SOURCE_ID', $indexed['waste'][8]);
            $this->assertSame('OPEN', $indexed['G26 actual revenue classification'][8]);
            $this->assertSame('OPEN', $indexed['V06 source row-level workbook/IDs'][8]);
            $this->assertSame('OPEN', $indexed['Accountant approval'][8]);
        } finally {
            $book->disconnectWorksheets();
        }
    }
}
