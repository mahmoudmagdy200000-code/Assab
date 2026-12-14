<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Operation;
use Modules\Admin\Services\ExportService;
use Modules\Branch\Models\Branch;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * Wave 8 G17 / G26:
 * Verifies ErpBatchService export + XLSX ledger trace:
 *   - 115.00 SAR sale = 100.00 net + 15.00 VAT posted once
 *   - Shift control row carries 0 revenue posting (no double-counting to 230.00)
 *   - Opens and verifies the generated batch XLSX and ExportService XLSX files.
 */
class Wave8G17G26ErpLedgerTraceTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $company;

    private Branch $branch;

    private AsabUser $accountant;

    private AsabUser $head;

    private string $outputDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->outputDirectory = (string) (getenv('WAVE8_EVIDENCE_DIR') ?: storage_path('framework/testing/wave8_g17_g26'));
        if (! is_dir($this->outputDirectory)) {
            mkdir($this->outputDirectory, 0775, true);
        }

        $this->company = AsabCompany::create([
            'name' => 'Wave 8 G17/G26 Co',
            'plan' => 'Professional',
            'status' => 'active',
        ]);
        $brand = AsabBrand::create([
            'company_id' => $this->company->id,
            'name' => 'Wave 8 G17/G26 Brand',
            'sub_status' => 'active',
            'status' => 'active',
        ]);
        $this->branch = Branch::factory()->create([
            'name' => 'G17/G26 Branch',
            'asab_brand_id' => $brand->id,
            'asab_company_id' => $this->company->id,
        ]);

        $this->accountant = $this->makeUser('g17-acc', 'accountant');
        $this->head = $this->makeUser('g17-head', 'head');
    }

    public function test_g17_g26_erp_batch_and_export_xlsx_record_115_once_and_shift_control_zero_revenue(): void
    {
        $branchUser = $this->makeUser('g17-branch', 'branch', [$this->branch->id]);

        $salesRes = $this->actingAs($branchUser, 'sanctum')
            ->postJson('/api/v1/company/me/branch/upload', [
                'reportType' => 'sales',
                'salesHalalas' => 11500,
                'netHalalas' => 10000,
                'vatHalalas' => 1500,
            ], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertCreated();

        $sale = Operation::findOrFail($salesRes->json('createdOperationId'));
        $sale->update([
            'public_id' => 'W8-G26-SALE-115',
            'operation_date' => '2026-12-14 10:00:00',
            'payload' => array_merge($sale->payload ?? [], [
                'grossHalalas' => 11500,
                'netHalalas' => 10000,
                'vatHalalas' => 1500,
                'revenuePosting' => true,
            ]),
        ]);

        $shiftControl = Operation::create([
            'public_id' => 'W8-G26-SHIFT-CTRL',
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'module_key' => 'shifts',
            'source_module' => 'shift_control',
            'source_id' => (string) Str::uuid(),
            'amount' => 0,
            'match' => 'exact',
            'status' => Operation::STATUS_PENDING,
            'erp_posted' => false,
            'operation_date' => '2026-12-14 10:00:00',
            'payload' => [
                'shiftSalesHalalas' => 11500,
                'controlOnly' => true,
                'revenuePosting' => false,
            ],
        ]);

        $appRes = $this->actingAs($this->accountant, 'sanctum')
            ->postJson('/api/v1/company/me/operations/'.$sale->id.'/approve');
        $this->assertSame(200, $appRes->getStatusCode(), (string) $appRes->getContent());
        $finalRes = $this->actingAs($this->head, 'sanctum')
            ->postJson('/api/v1/company/me/operations/'.$sale->id.'/final-approve', [], ['Idempotency-Key' => 'g26-final-'.$sale->id]);
        $this->assertSame(200, $finalRes->getStatusCode(), (string) $finalRes->getContent());

        // Shift control row is finalized as a control-only record (0 revenue)
        $shiftControl->update(['status' => Operation::STATUS_FINAL]);

        $batchRes = $this->actingAs($this->head, 'sanctum')
            ->postJson('/api/v1/erp/batches', [
                'operationIds' => [$sale->id, $shiftControl->id],
            ], ['Idempotency-Key' => 'g26-export-both'])
            ->assertCreated()
            ->json();

        $byModule = collect($batchRes['batches'])->keyBy('moduleKey');
        $this->assertSame(11500, (int) $byModule['sales']['totalAmountHalalas']);
        $this->assertSame(0, (int) $byModule['shifts']['totalAmountHalalas']);

        // Download & reopen actual ERP batch XLSX for sales and shifts
        $salesBatchPath = $this->downloadBatchXlsx($byModule['sales']['batchId'], 'w8_g26_sales_batch.xlsx');
        $shiftsBatchPath = $this->downloadBatchXlsx($byModule['shifts']['batchId'], 'w8_g26_shifts_batch.xlsx');

        $salesBatchRows = $this->readXlsx($salesBatchPath);
        $shiftsBatchRows = $this->readXlsx($shiftsBatchPath);

        $this->assertCount(2, $salesBatchRows);
        $this->assertSame('W8-G26-SALE-115', (string) $salesBatchRows[1][0]);
        $this->assertSame('sales', (string) $salesBatchRows[1][1]);
        $this->assertSame(11500, (int) $salesBatchRows[1][3]);

        $this->assertCount(2, $shiftsBatchRows);
        $this->assertSame('W8-G26-SHIFT-CTRL', (string) $shiftsBatchRows[1][0]);
        $this->assertSame('shifts', (string) $shiftsBatchRows[1][1]);
        $this->assertSame(0, (int) $shiftsBatchRows[1][3]);

        // Also open & reconcile ExportService operations XLSX (115.00 = 100.00 + 15.00 once)
        $export = app(ExportService::class);
        $opsXlsxPath = $export->operations('xlsx', $this->company->id, ['moduleKey' => 'sales'])->getFile()->getPathname();
        $opsRows = $this->readXlsx($opsXlsxPath);

        $this->assertCount(2, $opsRows);
        $this->assertSame('W8-G26-SALE-115', (string) $opsRows[1][0]);
        $this->assertSame('115.00', (string) $opsRows[1][4]);
        $this->assertSame('100.00', (string) $opsRows[1][12]);
        $this->assertSame('15.00', (string) $opsRows[1][13]);

        // Total recognized revenue across exported batches = 11500 halalas (10000 net + 1500 VAT), never 23000
        $totalRecognizedRevenueHalalas = (int) $salesBatchRows[1][3] + (int) $shiftsBatchRows[1][3];
        $this->assertSame(11500, $totalRecognizedRevenueHalalas);
    }

    private function downloadBatchXlsx(string $batchId, string $filename): string
    {
        $response = $this->actingAs($this->head, 'sanctum')
            ->get('/api/v1/erp/batches/'.$batchId.'/download.xlsx')
            ->assertOk();

        $sourcePath = $response->baseResponse->getFile()->getPathname();
        $targetPath = $this->outputDirectory.DIRECTORY_SEPARATOR.$filename;
        copy($sourcePath, $targetPath);

        return $targetPath;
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

    private function makeUser(string $prefix, string $role, array $branchIds = []): AsabUser
    {
        $user = AsabUser::create([
            'company_id' => $this->company->id,
            'name' => $prefix,
            'email' => $prefix.'-'.Str::uuid().'@erp.test',
            'password' => 'synthetic-test-password',
            'status' => 'active',
        ]);
        AsabUserRole::create([
            'user_id' => $user->id,
            'role_key' => $role,
            'scope' => $branchIds !== [] ? 'branch' : 'all',
            'branch_ids' => $branchIds,
        ]);
        CompanyUser::create(['user_id' => $user->id, 'company_id' => $this->company->id, 'role_key' => $role, 'status' => 'active']);

        return $user;
    }
}
