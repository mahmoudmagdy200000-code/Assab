<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\Asset;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Listeners\BridgeAssetToBranchReceipt;
use Modules\Branch\Models\Branch;
use Modules\FixedAssets\Models\PendingReceipt;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Csv;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class FixedAssetsImportStage3Test extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $company;
    private Branch $branchA;
    private Branch $branchB;
    private AsabUser $accountant;
    private array $fixturePaths = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = AsabCompany::create(['name' => 'FA Import Co', 'plan' => 'Professional', 'status' => 'active']);
        $brand = AsabBrand::create(['company_id' => $this->company->id, 'name' => 'Import Brand', 'sub_status' => 'active', 'status' => 'active']);
        $this->branchA = Branch::factory()->create(['name' => 'Import A', 'asab_brand_id' => $brand->id, 'asab_company_id' => $this->company->id]);
        $this->branchB = Branch::factory()->create(['name' => 'Import B', 'asab_brand_id' => $brand->id, 'asab_company_id' => $this->company->id]);
        $this->accountant = AsabUser::create(['company_id' => $this->company->id, 'name' => 'Importer', 'email' => 'importer@fa-stage3.test', 'password' => 'secret-password', 'status' => 'active']);
        AsabUserRole::create(['user_id' => $this->accountant->id, 'role_key' => 'accountant', 'scope' => 'all']);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $this->accountant->id, 'role_key' => 'accountant', 'status' => 'active']);
    }

    protected function tearDown(): void
    {
        foreach ($this->fixturePaths as $path) if (is_file($path)) @unlink($path);
        parent::tearDown();
    }

    private function actingAccountant()
    {
        return $this->actingAs($this->accountant, 'sanctum');
    }

    private function values(string $name = 'Stage3 asset', string $branchId = '', string $cost = '12.34'): array
    {
        return [$name, 'kitchen', $branchId ?: $this->branchA->id, 'INV-STAGE3', $cost, 60, 'Custodian', 'Stage 3 import'];
    }

    private function spreadsheet(string $format, array $rows, bool $arabic = false): UploadedFile
    {
        $headers = $arabic
            ? ['اسم الأصل', 'الفئة', 'معرّف الفرع', 'رقم الفاتورة', 'التكلفة (ر.س)', 'العمر الافتراضي (شهر)', 'أمين العهدة', 'ملاحظات']
            : ['Asset Name', 'Category', 'Branch ID', 'Invoice Number', 'Cost (SAR)', 'Useful Life (Months)', 'Custodian', 'Notes'];
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray($headers, null, 'A1');
        foreach ($rows as $index => $row) $sheet->fromArray($row, null, 'A'.($index + 2));

        $directory = storage_path('framework/testing');
        if (! is_dir($directory)) mkdir($directory, 0777, true);
        $path = $directory.DIRECTORY_SEPARATOR.'fa-stage3-'.bin2hex(random_bytes(8)).'.'.$format;
        $this->fixturePaths[] = $path;
        $writer = match ($format) {
            'xls' => new Xls($book),
            'xlsx' => new Xlsx($book),
            'csv' => new Csv($book),
        };
        $writer->save($path);
        $book->disconnectWorksheets();

        return new UploadedFile($path, basename($path), null, null, true);
    }

    private function preview(UploadedFile $file)
    {
        return $this->actingAccountant()->post('/api/v1/accountant/assets/import/preview', ['file' => $file]);
    }

    public function test_xls_xlsx_and_arabic_and_english_csv_are_parsed_from_real_file_contents(): void
    {
        foreach (['xls', 'xlsx', 'csv'] as $format) {
            $name = 'Actual '.$format.' '.bin2hex(random_bytes(3));
            $preview = $this->preview($this->spreadsheet($format, [$this->values($name)], $format === 'csv'))
                ->assertStatus(201)->assertJsonPath('summary.parsedRows', 1)->assertJsonPath('summary.validRows', 1);
            $this->assertSame($name, $preview->json('rows.0.asset.name'));
            $this->assertMatchesRegularExpression('/^row-\d+-[a-f0-9]{16}$/', $preview->json('rows.0.rowId'));
        }

        $englishCsv = $this->preview($this->spreadsheet('csv', [$this->values('English CSV')]))
            ->assertStatus(201)->assertJsonPath('rows.0.asset.name', 'English CSV');
        $this->assertSame(1234, $englishCsv->json('rows.0.asset.costHalalas'));
    }

    public function test_only_selected_valid_rows_are_persisted_and_receipt_bridge_is_preserved(): void
    {
        $file = $this->spreadsheet('csv', [
            $this->values('Selected A', (string) $this->branchA->id, '10.01'),
            $this->values('Unselected B', (string) $this->branchB->id, '20.02'),
            $this->values('Invalid category', (string) $this->branchA->id, '30.03'),
        ]);
        // Make the third row invalid after generation while retaining actual CSV encoding.
        $path = $file->getRealPath();
        $contents = file_get_contents($path);
        file_put_contents($path, str_replace('"Invalid category","kitchen"', '"Invalid category","not-a-category"', $contents));
        $file = new UploadedFile($path, 'selected.csv', 'text/csv', null, true);

        $preview = $this->preview($file)->assertStatus(201)->assertJsonPath('summary.parsedRows', 3);
        $rows = $preview->json('rows');
        $this->assertSame([], $rows[0]['errors']);
        $this->assertSame([], $rows[1]['errors']);
        $this->assertNotEmpty($rows[2]['errors']);

        $confirmResponse = $this->actingAccountant()->post('/api/v1/accountant/assets/import/'.$preview->json('batchId').'/confirm', [
            'file' => new UploadedFile($path, 'selected.csv', 'text/csv', null, true),
            'selectedRowIds' => json_encode([$rows[0]['rowId']], JSON_THROW_ON_ERROR),
        ]);
        $confirmResponse->assertStatus(201)->assertJsonPath('createdRows', 1)->assertJsonPath('createdAssets.0.name', 'Selected A');

        $this->assertSame(1, Asset::where('name', 'Selected A')->count());
        $this->assertSame(0, Asset::whereIn('name', ['Unselected B', 'Invalid category'])->count());
        $asset = Asset::where('name', 'Selected A')->firstOrFail();
        $this->assertSame(1001, $asset->cost);
        $this->assertSame(1, PendingReceipt::where('asab_asset_id', $asset->id)->where('recipient_branch_id', $this->branchA->id)->count());
    }

    public function test_invalid_or_unselected_row_ids_are_rejected_without_partial_writes(): void
    {
        $file = $this->spreadsheet('csv', [
            $this->values('Valid row'),
            $this->values('Invalid row'),
        ]);
        $path = $file->getRealPath();
        $contents = str_replace('"Invalid row","kitchen"', '"Invalid row","not-a-category"', file_get_contents($path));
        file_put_contents($path, $contents);
        $preview = $this->preview(new UploadedFile($path, 'rows.csv', 'text/csv', null, true))->assertStatus(201);
        $batchId = $preview->json('batchId');
        $rows = $preview->json('rows');
        $this->assertNotNull($batchId);
        $this->assertDatabaseHas('asab_fixed_asset_import_batches', ['id' => $batchId, 'company_id' => $this->company->id]);

        $invalidUnknownResponse = $this->actingAccountant()->post('/api/v1/accountant/assets/import/'.$batchId.'/confirm', [
            'file' => new UploadedFile($path, 'rows.csv', 'text/csv', null, true),
            'selectedRowIds' => ['row-999-0000000000000000'],
        ]);
        $invalidUnknownResponse->assertStatus(422)->assertJsonPath('error.code', 'IMPORT_ROW_INVALID');
        $invalidSelectedResponse = $this->actingAccountant()->post('/api/v1/accountant/assets/import/'.$batchId.'/confirm', [
            'file' => new UploadedFile($path, 'rows.csv', 'text/csv', null, true),
            'selectedRowIds' => [$rows[1]['rowId']],
        ]);
        $invalidSelectedResponse->assertStatus(422)->assertJsonPath('error.code', 'IMPORT_ROW_INVALID');

        $this->assertSame(0, Asset::count());
    }

    public function test_modified_file_replay_is_rejected_duplicate_preview_is_blocked_and_confirmation_is_idempotent(): void
    {
        $original = $this->spreadsheet('csv', [$this->values('Replay original')]);
        $path = $original->getRealPath();
        $originalBytes = file_get_contents($path);
        $preview = $this->preview($original)->assertStatus(201);
        $batchId = $preview->json('batchId');
        $rowId = $preview->json('rows.0.rowId');
        $this->assertDatabaseHas('asab_fixed_asset_import_batches', ['id' => $batchId, 'company_id' => $this->company->id]);

        file_put_contents($path, file_get_contents($path).'\n');
        $changed = new UploadedFile($path, 'changed.csv', 'text/csv', null, true);
        $this->actingAccountant()->post('/api/v1/accountant/assets/import/'.$batchId.'/confirm', ['file' => $changed, 'selectedRowIds' => [$rowId]])
            ->assertStatus(409)->assertJsonPath('error.code', 'IMPORT_FILE_CHANGED');
        $this->assertSame(0, Asset::where('name', 'Replay original')->count());

        file_put_contents($path, $originalBytes);
        $same = new UploadedFile($path, 'same.csv', 'text/csv', null, true);
        $result = $this->actingAccountant()->post('/api/v1/accountant/assets/import/'.$batchId.'/confirm', [
            'file' => $same, 'selectedRowIds' => [$rowId],
        ])->assertStatus(201)->assertJsonPath('createdRows', 1);
        $this->actingAccountant()->post('/api/v1/accountant/assets/import/'.$batchId.'/confirm', [
            'file' => new UploadedFile($path, 'same.csv', 'text/csv', null, true), 'selectedRowIds' => [$rowId],
        ])->assertStatus(200)->assertJsonPath('createdAssets.0.id', $result->json('createdAssets.0.id'));
        $this->preview(new UploadedFile($path, 'same.csv', 'text/csv', null, true))
            ->assertStatus(409)->assertJsonPath('error.code', 'IMPORT_DUPLICATE_FILE');
        $this->assertSame(1, Asset::where('name', 'Replay original')->count());
    }

    public function test_spreadsheet_extension_does_not_make_arbitrary_content_a_valid_workbook(): void
    {
        $bad = UploadedFile::fake()->createWithContent('not-a-workbook.xlsx', 'this is plain text, not an xlsx file');
        $this->preview($bad)->assertStatus(422)->assertJsonPath('error.code', 'IMPORT_FILE_UNREADABLE');
    }

    public function test_receipt_creation_failure_rolls_back_assets_and_keeps_import_retryable(): void
    {
        $file = $this->spreadsheet('csv', [$this->values('Receipt atomicity')]);
        $preview = $this->preview($file)->assertStatus(201);
        $batchId = $preview->json('batchId');
        $rowId = $preview->json('rows.0.rowId');
        $receiptBridge = \Mockery::mock(BridgeAssetToBranchReceipt::class);
        $receiptBridge->shouldReceive('createPendingReceiptForAsset')->once()->andThrow(new \RuntimeException('simulated receipt persistence failure'));
        $this->app->instance(BridgeAssetToBranchReceipt::class, $receiptBridge);

        $this->actingAccountant()->post('/api/v1/accountant/assets/import/'.$batchId.'/confirm', [
            'file' => $file,
            'selectedRowIds' => [$rowId],
        ])->assertStatus(500);

        $this->assertSame(0, Asset::where('name', 'Receipt atomicity')->count());
        $this->assertDatabaseHas('asab_fixed_asset_import_batches', ['id' => $batchId, 'status' => 'previewed']);
    }

    public function test_accountant_templates_are_real_authorized_workbooks_and_head_is_denied(): void
    {
        $template = $this->actingAccountant()->get('/api/v1/accountant/assets/import/template?format=xlsx&lang=en')->assertOk();
        $path = $template->baseResponse->getFile()->getPathname();
        $workbook = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
        $this->assertSame(['Asset Name', 'Category', 'Branch ID', 'Invoice Number', 'Cost (SAR)', 'Useful Life (Months)', 'Custodian', 'Notes'], $workbook->getSheet(0)->toArray()[1] ?? $workbook->getSheet(0)->toArray()[0]);
        $workbook->disconnectWorksheets();
        @unlink($path);

        $csv = $this->actingAccountant()->get('/api/v1/accountant/assets/import/template?format=csv&lang=ar')->assertOk()->getContent();
        $this->assertStringContainsString('اسم الأصل', $csv);
        $this->assertStringContainsString('معرّف الفرع', $csv);

        $head = AsabUser::create(['company_id' => $this->company->id, 'name' => 'Template head', 'email' => 'template-head@fa-stage3.test', 'password' => 'secret-password', 'status' => 'active']);
        AsabUserRole::create(['user_id' => $head->id, 'role_key' => 'head', 'scope' => 'all']);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $head->id, 'role_key' => 'head', 'status' => 'active']);
        $this->actingAs($head, 'sanctum')->get('/api/v1/accountant/assets/import/template?format=csv')->assertForbidden();
    }
}
