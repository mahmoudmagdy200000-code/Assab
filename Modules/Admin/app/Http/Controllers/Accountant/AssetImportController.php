<?php

namespace Modules\Admin\Http\Controllers\Accountant;

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Http\Controllers\AsabController;
use Modules\Admin\Http\Controllers\Concerns\MapsAssetSpreadsheet;
use Modules\Admin\Listeners\BridgeAssetToBranchReceipt;
use Modules\Admin\Models\Asset;
use Modules\Admin\Models\FixedAssetImportBatch;
use Modules\Admin\Services\AssetSequence;
use Modules\Admin\Services\TenantBranchResolver;
use Modules\Admin\Support\AssetEnums;
use Modules\Admin\Support\TenantContext;
use Modules\Branch\Models\Branch;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\Response;

class AssetImportController extends AsabController
{
    use MapsAssetSpreadsheet;

    private const AR_HEADERS = ['اسم الأصل', 'الفئة', 'معرّف الفرع', 'رقم الفاتورة', 'التكلفة (ر.س)', 'العمر الافتراضي (شهر)', 'أمين العهدة', 'ملاحظات'];
    private const EN_HEADERS = ['Asset Name', 'Category', 'Branch ID', 'Invoice Number', 'Cost (SAR)', 'Useful Life (Months)', 'Custodian', 'Notes'];
    private const FILE_RULE = ['required', 'file', 'extensions:xls,xlsx,csv', 'max:2048'];

    public function template(Request $request): Response
    {
        abort_if(app(TenantContext::class)->roleKey === 'head' && ! app(TenantContext::class)->isAdmin, 403);
        $format = strtolower((string) $request->query('format', 'xlsx'));
        abort_unless(in_array($format, ['xlsx', 'csv'], true), 422, 'format must be xlsx or csv');
        $headers = strtolower((string) $request->query('lang', 'ar')) === 'en' ? self::EN_HEADERS : self::AR_HEADERS;

        if ($format === 'csv') {
            return response("\xEF\xBB\xBF".implode(',', array_map(fn ($v) => '"'.str_replace('"', '""', $v).'"', $headers))."\r\n", 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename=asset-import-template.csv',
            ]);
        }

        $temporaryDirectory = storage_path('framework/cache');
        if (! is_dir($temporaryDirectory)) mkdir($temporaryDirectory, 0775, true);
        $temporaryBase = tempnam($temporaryDirectory, 'fa_template_');
        if ($temporaryBase === false) throw new \RuntimeException('Could not allocate the import template file.');
        $path = $temporaryBase.'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues($headers));
        $writer->close();
        @unlink($temporaryBase);

        return response()->download($path, 'asset-import-template.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    public function preview(Request $request): JsonResponse
    {
        return $this->run(function () use ($request) {
            $this->assertCanWrite();
            $request->validate(['file' => self::FILE_RULE]);
            $file = $request->file('file');
            $hash = hash_file('sha256', $file->getRealPath());
            $companyId = (string) $request->user()->company_id;

            if (FixedAssetImportBatch::where('company_id', $companyId)->where('file_hash', $hash)->exists()) {
                throw $this->duplicateFile();
            }

            [$headers, $rawRows] = $this->readSpreadsheet($file);
            $map = $this->mapAssetHeaders($headers);
            foreach (['name', 'category', 'branchId', 'cost'] as $required) {
                if (! isset($map[$required])) {
                    throw new AsabException('IMPORT_HEADER_INVALID', 'The file is missing a required column.', 'الملف لا يحتوي على عمود مطلوب.', 422, ['field' => $required]);
                }
            }

            $branches = $this->authorizedBranches($request);
            $rows = [];
            $seenSerials = [];
            foreach ($rawRows as $offset => $cells) {
                if (count(array_filter($cells, fn ($cell) => $cell !== null && trim((string) $cell) !== '')) === 0) {
                    continue;
                }
                $rowNumber = $offset + 2;
                $normalized = $this->normalizeRow($cells, $map, $branches, $companyId);
                $serial = $normalized['asset']['serial'];
                if ($serial !== null && isset($seenSerials[$serial])) {
                    $normalized['errors'][] = ['code' => 'SERIAL_DUPLICATE_IN_FILE', 'messageAr' => 'الرقم التسلسلي مكرر داخل الملف.', 'message' => 'Serial number is duplicated in this file.'];
                }
                if ($serial !== null) $seenSerials[$serial] = true;
                $rowId = 'row-'.($offset + 1).'-'.substr(hash('sha256', $hash.'|'.json_encode($cells, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 0, 16);
                $rows[] = ['rowId' => $rowId, 'rowNumber' => $rowNumber, 'selected' => $normalized['errors'] === [], ...$normalized];
            }
            if ($rows === []) {
                throw new AsabException('IMPORT_EMPTY', 'The file has no data rows.', 'الملف لا يحتوي على صفوف بيانات.', 422);
            }

            try {
                $batch = FixedAssetImportBatch::create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $companyId,
                    'created_by_id' => (string) $request->user()->id,
                    'file_name' => $file->getClientOriginalName(),
                    'file_hash' => $hash,
                    'status' => 'previewed',
                    'rows' => $rows,
                ]);
            } catch (QueryException $e) {
                if (FixedAssetImportBatch::where('company_id', $companyId)->where('file_hash', $hash)->exists()) {
                    throw $this->duplicateFile();
                }
                throw $e;
            }

            return $this->ok([
                'batchId' => $batch->id,
                'fileName' => $batch->file_name,
                'fileHash' => $batch->file_hash,
                'rows' => $rows,
                'summary' => ['parsedRows' => count($rows), 'validRows' => count(array_filter($rows, fn ($row) => $row['errors'] === [])), 'invalidRows' => count(array_filter($rows, fn ($row) => $row['errors'] !== []))],
                'branches' => $branches->map(fn (Branch $branch) => ['id' => (string) $branch->id, 'name' => (string) $branch->name])->values()->all(),
            ], 201);
        });
    }

    public function confirm(Request $request, string $batchId, BridgeAssetToBranchReceipt $receiptBridge): JsonResponse
    {
        return $this->run(function () use ($request, $batchId, $receiptBridge) {
            $this->assertCanWrite();
            if (is_string($request->input('selectedRowIds'))) {
                $decoded = json_decode($request->input('selectedRowIds'), true);
                if (is_array($decoded)) $request->merge(['selectedRowIds' => $decoded]);
            }
            $request->validate(['file' => self::FILE_RULE, 'selectedRowIds' => 'required|array|min:1', 'selectedRowIds.*' => 'required|string|max:96']);
            $file = $request->file('file');
            $hash = hash_file('sha256', $file->getRealPath());

            $batch = FixedAssetImportBatch::where('company_id', $request->user()->company_id)->whereKey($batchId)->firstOrFail();
            if (! hash_equals((string) $batch->file_hash, $hash)) {
                throw new AsabException('IMPORT_FILE_CHANGED', 'The selected file differs from the previewed file. Preview it again.', 'الملف مختلف عن الملف الذي تمت معاينته. أعد المعاينة.', 409);
            }
            if ($batch->status === 'confirmed') {
                return $this->ok($batch->result ?? []);
            }
            if ($batch->status !== 'previewed') {
                throw new AsabException('IMPORT_BATCH_CLOSED', 'The import batch is no longer open.', 'دفعة الاستيراد لم تعد مفتوحة.', 409);
            }

            [$headers, $rawRows] = $this->readSpreadsheet($file);
            $map = $this->mapAssetHeaders($headers);
            $branches = $this->authorizedBranches($request);
            $freshRows = [];
            $seenSerials = [];
            foreach ($rawRows as $offset => $cells) {
                if (count(array_filter($cells, fn ($cell) => $cell !== null && trim((string) $cell) !== '')) === 0) continue;
                $normalized = $this->normalizeRow($cells, $map, $branches, (string) $request->user()->company_id);
                $serial = $normalized['asset']['serial'];
                if ($serial !== null && isset($seenSerials[$serial])) $normalized['errors'][] = ['code' => 'SERIAL_DUPLICATE_IN_FILE', 'messageAr' => 'الرقم التسلسلي مكرر داخل الملف.', 'message' => 'Serial number is duplicated in this file.'];
                if ($serial !== null) $seenSerials[$serial] = true;
                $freshRows['row-'.($offset + 1).'-'.substr(hash('sha256', $hash.'|'.json_encode($cells, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 0, 16)] = $normalized;
            }

            $selected = array_values(array_unique($request->input('selectedRowIds')));
            $batchRows = collect($batch->rows)->keyBy('rowId');
            $selectedRows = [];
            foreach ($selected as $rowId) {
                $row = $batchRows->get($rowId);
                if ($row === null || ! isset($freshRows[$rowId])) {
                    throw new AsabException('IMPORT_ROW_INVALID', 'A selected row is not part of this file preview.', 'صف محدد لا ينتمي إلى معاينة هذا الملف.', 422, ['rowId' => $rowId]);
                }
                if (($row['errors'] ?? []) !== [] || $freshRows[$rowId]['errors'] !== []) {
                    throw new AsabException('IMPORT_ROW_INVALID', 'A selected row failed server validation.', 'صف محدد لم يجتز التحقق من الخادم.', 422, ['rowId' => $rowId, 'errors' => $freshRows[$rowId]['errors']]);
                }
                $selectedRows[] = $freshRows[$rowId]['asset'];
            }

            $newReceipts = [];
            AssetSequence::createBatch((string) $request->user()->company_id, count($selectedRows), function (array $publicIds) use ($batchId, $selected, $freshRows, $request, $branches, $receiptBridge, &$newReceipts) {
                // Asset creation, receipt requests and the idempotent batch result
                // commit together. A receipt DB failure must not leave a confirmed
                // import whose retry can no longer repair the branch workflow.
                $newReceipts = [];
                return DB::transaction(function () use ($publicIds, $batchId, $selected, $freshRows, $request, $branches, $receiptBridge, &$newReceipts) {
                    $locked = FixedAssetImportBatch::where('company_id', $request->user()->company_id)->whereKey($batchId)->lockForUpdate()->firstOrFail();
                    if ($locked->status === 'confirmed') return [];
                    if ($locked->status !== 'previewed') throw new AsabException('IMPORT_BATCH_CLOSED', 'The import batch is no longer open.', 'دفعة الاستيراد لم تعد مفتوحة.', 409);

                    $assets = [];
                    foreach ($selected as $rowId) {
                        $assetData = $freshRows[$rowId]['asset'];
                        $this->assertBranchIsAuthorized((string) $assetData['branchId'], $branches);
                        $cost = (int) $assetData['costHalalas'];
                        $asset = Asset::create([
                            'company_id' => $request->user()->company_id,
                            'public_id' => array_shift($publicIds),
                            'name' => $assetData['name'],
                            'category' => $assetData['category'],
                            'branch_id' => $assetData['branchId'],
                            'inv_num' => $assetData['invNum'],
                            'serial' => $assetData['serial'],
                            'cost' => $cost,
                            'original_value_documented' => true,
                            'book_value' => $cost,
                            'useful_life_months' => $assetData['usefulLifeMonths'] ?? 60,
                            'case_type' => 'acc_register',
                            'status' => 'pending_branch',
                            'custodian' => $assetData['custodian'],
                            'notes' => $assetData['notes'],
                            'submitted_by_id' => $request->user()->id,
                            'purchased_at' => $assetData['purchaseDate'] ?? now(),
                        ]);
                        $assets[] = $asset;
                        $receipt = $receiptBridge->createPendingReceiptForAsset($asset);
                        if ($receipt !== null) $newReceipts[] = [$asset, $receipt];
                    }

                    $result = [
                        'batchId' => $locked->id,
                        'createdRows' => count($assets),
                        'parsedRows' => count($locked->rows),
                        'createdAssets' => array_map(fn (Asset $asset) => ['id' => $asset->id, 'publicId' => $asset->public_id, 'name' => $asset->name, 'branchId' => $asset->branch_id, 'costHalalas' => (int) $asset->cost, 'status' => $asset->status], $assets),
                        'rejectedRows' => collect($locked->rows)->reject(fn ($row) => in_array($row['rowId'], $selected, true))->map(fn ($row) => ['rowId' => $row['rowId'], 'rowNumber' => $row['rowNumber'], 'errors' => $row['errors']])->values()->all(),
                    ];
                    $locked->update(['status' => 'confirmed', 'confirmed_at' => now(), 'result' => $result]);

                    return $assets;
                });
            });

            foreach ($newReceipts as [$asset, $receipt]) $receiptBridge->notifyBranchManager($asset, $receipt);
            $saved = FixedAssetImportBatch::whereKey($batchId)->firstOrFail()->result ?? [];

            return $this->ok($saved, 201);
        });
    }

    private function readSpreadsheet($file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());
        if (! in_array($extension, ['xls', 'xlsx', 'csv'], true)) {
            throw new AsabException('IMPORT_FORMAT_UNSUPPORTED', 'Only .xls, .xlsx and .csv files are supported.', 'الصيغ المدعومة هي XLS وXLSX وCSV فقط.', 422);
        }
        try {
            // Detect and parse the workbook content, not just the client filename.
            $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($file->getRealPath());
            $readerType = match ($extension) {
                'xls' => \PhpOffice\PhpSpreadsheet\Reader\Xls::class,
                'xlsx' => \PhpOffice\PhpSpreadsheet\Reader\Xlsx::class,
                'csv' => \PhpOffice\PhpSpreadsheet\Reader\Csv::class,
            };
            if (! $reader instanceof $readerType) {
                throw new \UnexpectedValueException('The detected file format differs from the extension.');
            }
            $reader->setReadDataOnly(true);
            $workbook = $reader->load($file->getRealPath());
            $rows = $workbook->getSheet(0)->toArray(null, false, false, false);
            $workbook->disconnectWorksheets();
        } catch (\Throwable $e) {
            throw new AsabException('IMPORT_FILE_UNREADABLE', 'The file content does not match a supported spreadsheet.', 'محتوى الملف لا يطابق صيغة جدول مدعومة.', 422);
        }
        if (count($rows) < 2) throw new AsabException('IMPORT_EMPTY', 'The file must include headers and data rows.', 'يجب أن يحتوي الملف على عناوين وصفوف بيانات.', 422);
        $headers = array_map(fn ($v) => trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $v)), array_shift($rows));
        return [$headers, array_values($rows)];
    }

    private function normalizeRow(array $cells, array $map, $branches, string $companyId): array
    {
        $get = fn (string $key) => isset($map[$key]) ? ($cells[$map[$key]] ?? null) : null;
        $errors = [];
        $name = trim((string) ($get('name') ?? ''));
        $categoryValue = trim((string) ($get('category') ?? ''));
        $branchValue = trim((string) ($get('branchId') ?? ''));
        $category = AssetEnums::canonicalCategory($categoryValue);
        if ($category === null || ! array_key_exists($category, AssetEnums::CATEGORIES)) $category = null;
        $branch = $branches->first(fn (Branch $candidate) => (string) $candidate->id === $branchValue);
        if (! $branch && $branchValue !== '') {
            $matches = $branches->filter(fn (Branch $candidate) => mb_strtolower(trim($candidate->name)) === mb_strtolower($branchValue));
            if ($matches->count() === 1) $branch = $matches->first();
        }
        $costValue = trim((string) ($get('cost') ?? ''));
        try { $cost = $costValue === '' ? -1 : $this->toImportHalalas($costValue); } catch (\Throwable) { $cost = -1; }
        $life = trim((string) ($get('usefulLife') ?? ''));
        $usefulLife = $life === '' ? null : (int) preg_replace('/[^0-9]/', '', $life);
        if ($name === '') $errors[] = ['code' => 'NAME_REQUIRED', 'messageAr' => 'اسم الأصل مطلوب.', 'message' => 'Asset name is required.'];
        if ($category === null) $errors[] = ['code' => 'CATEGORY_INVALID', 'messageAr' => 'الفئة غير معروفة.', 'message' => 'Category is not recognized.'];
        if (! $branch) $errors[] = ['code' => 'BRANCH_INVALID', 'messageAr' => 'اختر فرعاً مسنداً من قائمة الفروع.', 'message' => 'Select an assigned branch.'];
        if ($cost < 0) $errors[] = ['code' => 'COST_INVALID', 'messageAr' => 'التكلفة يجب أن تكون رقماً غير سالب بالريال.', 'message' => 'Cost must be a non-negative SAR amount.'];
        if ($usefulLife !== null && ! in_array($usefulLife, AssetEnums::USEFUL_LIFE_MONTHS, true)) $errors[] = ['code' => 'USEFUL_LIFE_INVALID', 'messageAr' => 'العمر الافتراضي غير مدعوم.', 'message' => 'Useful life is not supported.'];
        $serial = trim((string) ($get('serial') ?? '')) ?: null;
        if ($serial !== null && Asset::where('company_id', $companyId)->where('serial', $serial)->exists()) $errors[] = ['code' => 'SERIAL_DUPLICATE', 'messageAr' => 'الرقم التسلسلي مسجل مسبقاً.', 'message' => 'Serial number already exists.'];

        return [
            'asset' => ['name' => $name, 'category' => $category, 'branchId' => $branch?->id, 'branchName' => $branch?->name, 'invNum' => trim((string) ($get('invNum') ?? '')) ?: null, 'serial' => $serial, 'costHalalas' => $cost, 'usefulLifeMonths' => $usefulLife, 'custodian' => trim((string) ($get('custodian') ?? '')) ?: null, 'notes' => trim((string) ($get('notes') ?? '')) ?: null, 'purchaseDate' => trim((string) ($get('purchasedAt') ?? '')) ?: null],
            'errors' => $errors,
        ];
    }

    private function authorizedBranches(Request $request)
    {
        $ids = app(TenantBranchResolver::class)->legacyBranchIds(app(TenantContext::class));
        return Branch::query()->when($ids !== null, fn ($q) => $q->whereIn('id', $ids), fn ($q) => $q->where('asab_company_id', $request->user()->company_id))->orderBy('name')->get(['id', 'name', 'asab_company_id']);
    }

    private function toImportHalalas(string $value): int
    {
        $value = strtr(trim($value), [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٫' => '.', '٬' => ',',
        ]);
        $value = preg_replace('/(?:SAR|ر\.س|ريال|ر\.ع|\s)/iu', '', $value);
        $value = str_replace(',', '', $value);
        if (! preg_match('/\A\d+(?:\.\d{1,2})?\z/', $value)) throw new \InvalidArgumentException('Invalid SAR amount.');
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }

    private function assertBranchIsAuthorized(string $branchId, $branches): void
    {
        if (! $branches->contains(fn (Branch $branch) => (string) $branch->id === $branchId)) throw (new \Illuminate\Database\Eloquent\ModelNotFoundException)->setModel(Branch::class);
    }

    private function assertCanWrite(): void
    {
        $ctx = app(TenantContext::class);
        if ($ctx->roleKey === 'head' && ! $ctx->isAdmin) {
            throw new AsabException('ROLE_FORBIDDEN', 'Head accountant has read-only access to fixed assets.', 'رئيس الحسابات يملك صلاحية قراءة فقط على الأصول الثابتة.', 403);
        }
    }

    private function duplicateFile(): AsabException
    {
        return new AsabException('IMPORT_DUPLICATE_FILE', 'This file was already imported or previewed. Select a changed file and preview it again.', 'سبق رفع هذا الملف أو معاينته. اختر ملفاً جديداً وأعد المعاينة.', 409);
    }
}
