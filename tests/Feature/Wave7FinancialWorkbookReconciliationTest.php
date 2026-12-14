<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Operation;
use Modules\Admin\Services\ErpBatchService;
use Modules\Branch\Models\Branch;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * Wave 7 G17/G26 synthetic workbook trace. This exercises the application's
 * actual ERP XLSX endpoint and reopens every produced file. It is deliberately
 * a fixture, not a replay of the historical V06 log (row-level V06 inputs were
 * not included in the supplied evidence archive).
 */
class Wave7FinancialWorkbookReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $company;

    private Branch $branch;

    private AsabUser $head;

    private string $outputDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->outputDirectory = (string) getenv('WAVE7_AGENT1_OUTPUT_DIR');
        $this->assertNotSame('', $this->outputDirectory, 'Evidence output must be a dedicated TESTENV path.');
        if (! is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0775, true);
        }

        $this->company = AsabCompany::create(['name' => 'Wave 7 Synthetic Co', 'plan' => 'Professional', 'status' => 'active']);
        $brand = AsabBrand::create(['company_id' => $this->company->id, 'name' => 'Synthetic brand', 'sub_status' => 'active', 'status' => 'active']);
        $this->branch = Branch::factory()->create(['asab_brand_id' => $brand->id, 'asab_company_id' => $this->company->id]);
        $this->head = $this->user('head', 'wave7-head@example.test');
    }

    public function test_synthetic_115_sale_is_exported_once_and_shift_value_is_control_only(): void
    {
        $sale = $this->operation(
            publicId: 'W7-SYN-SALE-115',
            module: 'sales',
            sourceModule: 'synthetic_pos_sale',
            sourceId: 'W7-SYN-SOURCE-SALE-001',
            payload: [
                'salesEventId' => 'W7-SYN-EVENT-001',
                'quantity' => 1,
                'sku' => 'W7-SYN-ITEM-001',
                'grossHalalas' => 11500,
                'netHalalas' => 10000,
                'vatHalalas' => 1500,
                'paymentHalalas' => ['card' => 5000, 'apps' => 2500, 'cash' => 4000],
                'revenuePosting' => true,
            ],
        );
        $shift = $this->operation(
            publicId: 'W7-SYN-SHIFT-115',
            module: 'shifts',
            sourceModule: 'synthetic_shift_control',
            sourceId: 'W7-SYN-SOURCE-SHIFT-001',
            payload: [
                'salesEventId' => 'W7-SYN-EVENT-001',
                'shiftSalesHalalas' => 11500,
                'controlOnly' => true,
                'revenuePosting' => false,
            ],
        );

        $saleBatch = app(ErpBatchService::class)->addToReadyBatch($sale, $this->head);
        $shiftBatch = app(ErpBatchService::class)->addToReadyBatch($shift, $this->head);
        $saleWorkbookRows = $this->downloadAndOpenBatchWorkbook($saleBatch->batch_id, 'synthetic-sales-115.xlsx');
        $shiftWorkbookRows = $this->downloadAndOpenBatchWorkbook($shiftBatch->batch_id, 'synthetic-shift-control-115.xlsx');

        $this->assertCount(2, $saleWorkbookRows, 'Sales workbook must contain a header and exactly one operation row.');
        $this->assertCount(2, $shiftWorkbookRows, 'Shift workbook must contain a header and exactly one control row.');
        $this->assertSame($sale->public_id, $saleWorkbookRows[1][0]);
        $this->assertSame('sales', $saleWorkbookRows[1][1]);
        $this->assertSame((float) $sale->amount, (float) $saleWorkbookRows[1][3]);
        $this->assertSame($shift->public_id, $shiftWorkbookRows[1][0]);
        $this->assertSame('shifts', $shiftWorkbookRows[1][1]);
        $this->assertSame((float) $shift->amount, (float) $shiftWorkbookRows[1][3]);

        $this->assertSame(1, (int) data_get($sale->payload, 'quantity'));
        $this->assertSame(10000, (int) data_get($sale->payload, 'netHalalas'));
        $this->assertSame(1500, (int) data_get($sale->payload, 'vatHalalas'));
        $this->assertSame(11500, (int) data_get($sale->payload, 'grossHalalas'));
        $this->assertSame(11500, array_sum(data_get($sale->payload, 'paymentHalalas')));
        $this->assertTrue((bool) data_get($sale->payload, 'revenuePosting'));
        $this->assertTrue((bool) data_get($shift->payload, 'controlOnly'));
        $this->assertFalse((bool) data_get($shift->payload, 'revenuePosting'));

        $this->writeReconciliationWorkbook(
            $sale,
            $shift,
            $saleBatch,
            $shiftBatch,
            $saleWorkbookRows[1],
            $shiftWorkbookRows[1],
        );
        $this->assertRevenueClassificationByReopeningWorkbook();
    }

    private function user(string $role, string $email): AsabUser
    {
        $user = AsabUser::create([
            'company_id' => $this->company->id,
            'name' => $role,
            'email' => $email,
            'password' => 'synthetic-test-password',
            'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $user->id, 'role_key' => $role, 'scope' => 'all', 'branch_ids' => []]);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $user->id, 'role_key' => $role, 'status' => 'active']);

        return $user;
    }

    private function operation(string $publicId, string $module, string $sourceModule, string $sourceId, array $payload): Operation
    {
        return Operation::create([
            'public_id' => $publicId,
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'module_key' => $module,
            'source_module' => $sourceModule,
            'source_id' => $sourceId,
            'payload' => $payload,
            'amount' => 11500,
            'match' => 'exact',
            'origin' => 'synthetic-wave7-test',
            'channel' => 'synthetic-fixture',
            'status' => Operation::STATUS_FINAL,
            'erp_posted' => false,
            'operation_date' => '2026-12-14 12:00:00',
        ]);
    }

    /** @return array<int,array<int,mixed>> */
    private function downloadAndOpenBatchWorkbook(string $batchId, string $fileName): array
    {
        $response = $this->actingAs($this->head, 'sanctum')
            ->get('/api/v1/erp/batches/'.$batchId.'/download.xlsx')
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $temporaryPath = $response->baseResponse->getFile()->getPathname();
        $savedPath = $this->outputDirectory.DIRECTORY_SEPARATOR.$fileName;
        $this->assertTrue(copy($temporaryPath, $savedPath), 'Generated XLSX should be preserved as test evidence.');

        $book = IOFactory::load($savedPath);
        try {
            return $book->getActiveSheet()->toArray(null, true, false, false);
        } finally {
            $book->disconnectWorksheets();
        }
    }

    /** @param array<int,mixed> $saleExportRow @param array<int,mixed> $shiftExportRow */
    private function writeReconciliationWorkbook(
        Operation $sale,
        Operation $shift,
        \Modules\Admin\Models\ErpBatch $saleBatch,
        \Modules\Admin\Models\ErpBatch $shiftBatch,
        array $saleExportRow,
        array $shiftExportRow,
    ): void
    {
        $book = new Spreadsheet();
        $source = $book->getActiveSheet();
        $source->setTitle('Synthetic_Source');
        $source->fromArray([
            ['source_id', 'source_type', 'operation_public_id', 'event_id', 'quantity', 'gross_halalas', 'net_halalas', 'vat_halalas', 'card_halalas', 'apps_halalas', 'cash_halalas', 'revenue_posting_count'],
            [$sale->source_id, 'POS_SALE_REVENUE', $sale->public_id, 'W7-SYN-EVENT-001', 1, 11500, 10000, 1500, 5000, 2500, 4000, 1],
            [$shift->source_id, 'SHIFT_CONTROL_ONLY', $shift->public_id, 'W7-SYN-EVENT-001', 'N/A', 11500, 'N/A', 'N/A', 'N/A', 'N/A', 'N/A', 0],
        ], null, 'A1', true);

        $export = $book->createSheet();
        $export->setTitle('Application_ERP_XLSX');
        $export->fromArray([
            ['row_type', 'operation_public_id', 'module', 'branch_id', 'amount_halalas', 'status', 'operation_date'],
            ['REVENUE', $saleExportRow[0], $saleExportRow[1], $saleExportRow[2], $saleExportRow[3], $saleExportRow[4], $saleExportRow[5]],
            ['CONTROL_ONLY', $shiftExportRow[0], $shiftExportRow[1], $shiftExportRow[2], $shiftExportRow[3], $shiftExportRow[4], $shiftExportRow[5]],
        ], null, 'A1', true);

        $reconciliation = $book->createSheet();
        $reconciliation->setTitle('XT34_Reconciliation');
        $reconciliation->fromArray([
            ['event_id', 'source_id', 'operation_public_id', 'operation_module', 'operation_status', 'batch_id', 'batch_status', 'branch_id', 'export_amount_halalas', 'accounting_classification', 'revenue_amount_halalas', 'revenue_row_count', 'linkage_note'],
            ['W7-SYN-EVENT-001', $sale->source_id, $sale->public_id, $saleExportRow[1], $saleExportRow[4], $saleBatch->batch_id, $saleBatch->status, $saleExportRow[2], (int) $saleExportRow[3], 'REVENUE_ONCE', 11500, 1, 'POS sale source and ERP sales row link by source_id + public_id + event_id'],
            ['W7-SYN-EVENT-001', $shift->source_id, $shift->public_id, $shiftExportRow[1], $shiftExportRow[4], $shiftBatch->batch_id, $shiftBatch->status, $shiftExportRow[2], (int) $shiftExportRow[3], 'CONTROL_ONLY_NO_REVENUE', 0, 0, 'Shift control links to the same salesEventId; retained as control evidence, excluded from revenue'],
        ], null, 'A1', true);

        $summary = $book->createSheet();
        $summary->setTitle('XT34_Open_Items');
        $summary->fromArray([
            ['check', 'expected', 'observed', 'result', 'reason'],
            ['Synthetic sale gross = net + VAT (halalas)', 11500, (int) data_get($sale->payload, 'netHalalas') + (int) data_get($sale->payload, 'vatHalalas'), 'PASS', 'Controlled synthetic fixture'],
            ['Synthetic sale payment split (halalas)', 11500, array_sum(data_get($sale->payload, 'paymentHalalas')), 'PASS', 'Controlled synthetic fixture'],
            ['V06 source row IDs supplied', 'required', 'not present in supplied archive', 'OPEN', 'Historical row-level replay is not evidenced'],
            ['V06 observed aggregate (halalas)', 41426, 41426, 'ARITHMETIC_ONLY', '11500 + 11500 + 10926 + 7500; arithmetic does not identify posting rows'],
            ['V06 amount 10926 halalas', 'row ID/type/sign required', 'not supplied', 'OPEN', 'No original row-level source or workbook'],
            ['V06 amount 7500 halalas', 'row ID/type/sign required', 'not supplied', 'OPEN', 'No original row-level source or workbook'],
            ['Accountant sign-off', 'required', 'not provided', 'OPEN', 'No human signature supplied'],
        ]);

        $book->setActiveSheetIndex(0);
        $path = $this->outputDirectory.DIRECTORY_SEPARATOR.'wave7-g17-g26-synthetic-reconciliation.xlsx';
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();
    }

    private function assertRevenueClassificationByReopeningWorkbook(): void
    {
        $path = $this->outputDirectory.DIRECTORY_SEPARATOR.'wave7-g17-g26-synthetic-reconciliation.xlsx';
        $book = IOFactory::load($path);
        try {
            $sheet = $book->getSheetByName('XT34_Reconciliation');
            $rows = $sheet?->toArray(null, true, false, false) ?? [];
            $this->assertCount(3, $rows);
            $this->assertContains('W7-SYN-SALE-115', $rows[1]);
            $this->assertContains('W7-SYN-SHIFT-115', $rows[2]);
            foreach (array_slice($rows, 1) as $row) {
                foreach ($row as $column => $value) {
                    $this->assertNotNull($value, "Reconciliation row {$row[2]} has a null value in column {$column}.");
                    $this->assertNotSame('', trim((string) $value), "Reconciliation row {$row[2]} has a blank value in column {$column}.");
                }
            }

            $sale = $rows[1];
            $this->assertSame('W7-SYN-EVENT-001', $sale[0]);
            $this->assertSame('W7-SYN-SOURCE-SALE-001', $sale[1]);
            $this->assertSame('W7-SYN-SALE-115', $sale[2]);
            $this->assertSame('sales', $sale[3]);
            $this->assertSame('final-approved', $sale[4]);
            $this->assertSame('ready', $sale[6]);
            $this->assertNotSame('', (string) $sale[7], 'Sale branch id must be visible in the reconciliation.');
            $this->assertSame(11500, (int) $sale[8]);
            $this->assertSame('REVENUE_ONCE', $sale[9]);
            $this->assertSame(11500, (int) $sale[10]);
            $this->assertSame(1, (int) $sale[11]);
            $this->assertStringContainsString('source_id + public_id + event_id', (string) $sale[12]);

            $shift = $rows[2];
            $this->assertSame('W7-SYN-EVENT-001', $shift[0]);
            $this->assertSame('W7-SYN-SOURCE-SHIFT-001', $shift[1]);
            $this->assertSame('W7-SYN-SHIFT-115', $shift[2]);
            $this->assertSame('shifts', $shift[3]);
            $this->assertSame('final-approved', $shift[4]);
            $this->assertSame('ready', $shift[6]);
            $this->assertNotSame('', (string) $shift[7], 'Shift branch id must be visible in the reconciliation.');
            $this->assertSame(11500, (int) $shift[8]);
            $this->assertSame('CONTROL_ONLY_NO_REVENUE', $shift[9]);
            $this->assertSame(0, (int) $shift[10], 'Control row explicitly contributes zero revenue.');
            $this->assertSame(0, (int) $shift[11], 'Control row explicitly contributes zero revenue rows.');
            $this->assertStringContainsString('same salesEventId', (string) $shift[12]);

            $summary = $book->getSheetByName('XT34_Open_Items')?->toArray(null, true, false, false) ?? [];
            $summaryRows = collect(array_slice($summary, 1))->keyBy(0);
            $this->assertSame('OPEN', $summaryRows['V06 source row IDs supplied'][3]);
            $this->assertSame('OPEN', $summaryRows['Accountant sign-off'][3]);
        } finally {
            $book->disconnectWorksheets();
        }
    }
}
