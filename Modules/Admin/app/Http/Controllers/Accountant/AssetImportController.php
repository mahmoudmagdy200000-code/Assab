<?php

namespace Modules\Admin\Http\Controllers\Accountant;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;
use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Http\Controllers\AsabController;
use Modules\Admin\Http\Controllers\Concerns\MapsAssetSpreadsheet;
use Modules\Admin\Listeners\BridgeAssetToBranchReceipt;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\Asset;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\FixedAssetImportBatch;
use Modules\Admin\Services\AssetSequence;
use Modules\Admin\Services\FixedAssetSpreadsheetValues;
use Modules\Admin\Services\TenantBranchResolver;
use Modules\Admin\Support\AssetEnums;
use Modules\Admin\Support\TenantContext;
use Modules\Branch\Models\Branch;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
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
            $companyId = $this->importCompany($request);
            $request->validate(['file' => self::FILE_RULE]);
            $file = $request->file('file');
            $hash = hash_file('sha256', $file->getRealPath());
            $actor = $request->user();
            $branches = $this->authorizedBranches($companyId);
            $rows = $this->parseRows($file, $hash, $branches, $companyId);

            // The unique company/file key also resolves simultaneous previews.
            // Only the original accountant can recover a still-open batch.
            $batch = FixedAssetImportBatch::firstOrCreate(
                ['company_id' => $companyId, 'file_hash' => $hash],
                ['created_by_id' => $actor->id, 'file_name' => $file->getClientOriginalName(), 'status' => 'previewed', 'rows' => $rows],
            );
            $created = $batch->wasRecentlyCreated;
            $batch = DB::transaction(function () use ($batch, $actor, $companyId, $rows) {
                $batch = FixedAssetImportBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
                if ($batch->status !== 'previewed' || $batch->created_by_id !== $actor->id) {
                    throw $this->duplicateFile();
                }
                $this->assertCurrentGrant($actor, $companyId);
                // Never return stored preview data after the accountant's scope changes.
                // The file hash fixes row positions, including for previews from R1.
                $priorIds = array_column($batch->rows, 'rowId', 'rowNumber');
                foreach ($rows as &$row) {
                    $row['rowId'] = $priorIds[$row['rowNumber']] ?? $row['rowId'];
                }
                unset($row);
                $batch->update(['rows' => $rows]);

                return $batch;
            });

            $rows = $batch->rows;
            $validRows = count(array_filter($rows, fn ($row) => $row['selected']));

            return $this->ok([
                'batchId' => $batch->id,
                'fileName' => $batch->file_name,
                'fileHash' => $batch->file_hash,
                'rows' => $rows,
                'summary' => ['parsedRows' => count($rows), 'validRows' => $validRows, 'invalidRows' => count($rows) - $validRows],
                'branches' => $branches->map(fn (Branch $branch) => ['id' => (string) $branch->id, 'name' => (string) $branch->name])->values()->all(),
            ], $created ? 201 : 200);
        });
    }

    public function confirm(Request $request, string $batchId, BridgeAssetToBranchReceipt $receiptBridge): JsonResponse
    {
        return $this->run(function () use ($request, $batchId, $receiptBridge) {
            $companyId = $this->importCompany($request);
            $actor = $request->user();
            if (is_string($request->input('selectedRowIds'))) {
                $decoded = json_decode($request->input('selectedRowIds'), true);
                if (is_array($decoded)) {
                    $request->merge(['selectedRowIds' => $decoded]);
                }
            }
            $request->validate(['file' => self::FILE_RULE, 'selectedRowIds' => 'required|array|min:1', 'selectedRowIds.*' => 'required|string|max:96']);
            $file = $request->file('file');
            $hash = hash_file('sha256', $file->getRealPath());
            $selected = array_values(array_unique($request->input('selectedRowIds')));

            [$result, $status] = AssetSequence::createBatch(
                $companyId,
                count($selected),
                fn (array $publicIds) => DB::transaction(function () use ($batchId, $actor, $companyId, $file, $hash, $selected, $receiptBridge, $publicIds) {
                    $batch = FixedAssetImportBatch::where('company_id', $companyId)
                        ->where('created_by_id', $actor->id)->whereKey($batchId)->lockForUpdate()->firstOrFail();
                    if (! hash_equals((string) $batch->file_hash, $hash)) {
                        throw new AsabException('IMPORT_FILE_CHANGED', 'The selected file differs from the previewed file. Preview it again.', 'الملف مختلف عن الملف الذي تمت معاينته. أعد المعاينة.', 409);
                    }

                    if ($batch->status === 'previewed') {
                        // Separate files in one company can carry the same serial.
                        // Serialize the company-wide check and write without changing Admin uploads.
                        AsabCompany::whereKey($companyId)->lockForUpdate()->firstOrFail();
                    }
                    $this->assertCurrentGrant($actor, $companyId);
                    $branches = $this->authorizedBranches($companyId);
                    if ($batch->status === 'confirmed') {
                        return [$this->authorizedReplay($batch, $selected, $branches), 200];
                    }
                    if ($batch->status !== 'previewed') {
                        throw new AsabException('IMPORT_BATCH_CLOSED', 'The import batch is no longer open.', 'دفعة الاستيراد لم تعد مفتوحة.', 409);
                    }

                    $previewRows = collect($batch->rows)->keyBy('rowId');
                    $freshRows = collect($this->parseRows($file, $hash, $branches, $companyId))->keyBy('rowNumber');
                    $assets = [];
                    $receipts = [];
                    foreach ($selected as $rowId) {
                        $preview = $previewRows->get($rowId);
                        $row = $preview ? $freshRows->get($preview['rowNumber']) : null;
                        if (! $preview || ! $row || $preview['errors'] !== [] || $row['errors'] !== []
                            || $preview['asset']['branchId'] !== $row['asset']['branchId']) {
                            throw $this->invalidRow($rowId, $row['errors'] ?? []);
                        }
                        $data = $row['asset'];
                        // Use MySQL's actual collation and a current read, including
                        // any asset this transaction just inserted from the same file.
                        if ($data['serial'] !== null && $this->serialQuery($companyId, $data['serial'])->lockForUpdate()->first(['id'])) {
                            throw $this->invalidRow($rowId, [$this->duplicateSerialError()]);
                        }

                        $asset = Asset::create([
                            'company_id' => $companyId,
                            'public_id' => array_shift($publicIds),
                            'name' => $data['name'],
                            'category' => $data['category'],
                            'branch_id' => $data['branchId'],
                            'inv_num' => $data['invNum'],
                            'serial' => $data['serial'],
                            'cost' => $data['costHalalas'],
                            'original_value_documented' => true,
                            'book_value' => $data['costHalalas'],
                            'useful_life_months' => $data['usefulLifeMonths'] ?? 60,
                            'case_type' => 'acc_register',
                            'status' => 'pending_branch',
                            'custodian' => $data['custodian'],
                            'notes' => $data['notes'],
                            'submitted_by_id' => $actor->id,
                            'purchased_at' => $data['purchaseDate'] ?? now(),
                        ]);
                        $receipt = $receiptBridge->createPendingReceiptForAsset($asset);
                        if ($receipt === null) {
                            throw new \LogicException('A new branch asset requires a pending receipt.');
                        }
                        $assets[] = $asset;
                        $receipts[] = [$asset, $receipt];
                    }

                    $result = [
                        'batchId' => $batch->id,
                        'createdRows' => count($assets),
                        'parsedRows' => count($batch->rows),
                        'createdAssets' => array_map(fn (Asset $asset) => ['id' => $asset->id, 'publicId' => $asset->public_id, 'name' => $asset->name, 'branchId' => $asset->branch_id, 'costHalalas' => (int) $asset->cost, 'status' => $asset->status], $assets),
                        'rejectedRows' => $previewRows->except($selected)->map(fn ($row) => ['rowId' => $row['rowId'], 'rowNumber' => $row['rowNumber'], 'errors' => $row['errors']])->values()->all(),
                    ];
                    $batch->update(['status' => 'confirmed', 'confirmed_at' => now(), 'result' => $result + ['_selectedRowIds' => $selected]]);
                    DB::afterCommit(function () use ($receiptBridge, $receipts) {
                        foreach ($receipts as [$asset, $receipt]) {
                            $receiptBridge->notifyBranchManager($asset, $receipt);
                        }
                    });

                    return [$result, 201];
                }),
            );

            return $this->ok($result, $status);
        });
    }

    private function authorizedReplay(FixedAssetImportBatch $batch, array $selected, Collection $branches): array
    {
        $result = $batch->result ?? [];
        $assets = $result['createdAssets'] ?? [];
        $previewRows = collect($batch->rows)->keyBy('rowId');
        // Stage 3 R1 results recorded every unselected row. Recover the exact
        // selection from that complement when the explicit field is absent.
        $confirmed = $result['_selectedRowIds'] ?? $previewRows
            ->except(array_column($result['rejectedRows'] ?? [], 'rowId'))->keys()->all();
        if ($confirmed === [] || count($confirmed) !== count($assets)
            || count($confirmed) !== ($result['createdRows'] ?? null)) {
            throw $this->selectionChanged();
        }
        foreach ($confirmed as $rowId) {
            $this->assertBranchIsAuthorized($previewRows->get($rowId)['asset']['branchId'] ?? null, $branches);
        }
        foreach ($assets as $asset) {
            $this->assertBranchIsAuthorized($asset['branchId'] ?? null, $branches);
        }
        $currentAssets = Asset::where('company_id', $batch->company_id)
            ->whereIn('id', array_column($assets, 'id'))->get(['id', 'branch_id']);
        if ($currentAssets->count() !== count($assets)) {
            throw (new ModelNotFoundException)->setModel(Asset::class);
        }
        foreach ($currentAssets as $asset) {
            $this->assertBranchIsAuthorized($asset->branch_id, $branches);
        }
        sort($confirmed, SORT_STRING);
        sort($selected, SORT_STRING);
        if ($confirmed !== $selected) {
            throw $this->selectionChanged();
        }

        unset($result['_selectedRowIds']);

        return $result;
    }

    private function parseRows($file, string $hash, Collection $branches, string $companyId): array
    {
        [$headers, $rawRows, $excelDates] = $this->readSpreadsheet($file);
        $map = $this->mapAssetHeaders($headers);
        foreach (['name', 'category', 'branchId', 'cost'] as $required) {
            if (! isset($map[$required])) {
                throw new AsabException('IMPORT_HEADER_INVALID', 'The file is missing a required column.', 'الملف لا يحتوي على عمود مطلوب.', 422, ['field' => $required]);
            }
        }

        $rows = [];
        $seenSerials = [];
        foreach ($rawRows as $offset => $cells) {
            if (count(array_filter($cells, fn ($cell) => $cell !== null && trim((string) $cell) !== '')) === 0) {
                continue;
            }
            $normalized = $this->normalizeRow($cells, $map, $branches, $companyId, $excelDates[$offset] ?? null);
            $serial = $normalized['asset']['serial'];
            if ($serial !== null && isset($seenSerials[$serial])) {
                $normalized['errors'][] = ['code' => 'SERIAL_DUPLICATE_IN_FILE', 'messageAr' => 'الرقم التسلسلي مكرر داخل الملف.', 'message' => 'Serial number is duplicated in this file.'];
            }
            if ($serial !== null) {
                $seenSerials[$serial] = true;
            }
            $rowId = 'row-'.($offset + 1).'-'.substr(hash('sha256', $hash.'|'.json_encode($cells, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 0, 16);
            $rows[] = ['rowId' => $rowId, 'rowNumber' => $offset + 2, 'selected' => $normalized['errors'] === [], ...$normalized];
        }
        if ($rows === []) {
            throw new AsabException('IMPORT_EMPTY', 'The file has no data rows.', 'الملف لا يحتوي على صفوف بيانات.', 422);
        }

        return $rows;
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
            if ($reader instanceof Csv) {
                // Validate the actual text e.g. "60.0", before numeric binding
                // can turn it into 60 or strip precision from a large amount.
                $reader->setValueBinder(new StringValueBinder);
            }
            $workbook = $reader->load($file->getRealPath());
            $sheet = $workbook->getSheet(0);
            $rows = $sheet->toArray(null, false, false, false);
            $excelDates = [];
            $dateColumn = $this->mapAssetHeaders($rows[0] ?? [])['purchasedAt'] ?? null;
            if ($extension !== 'csv' && $dateColumn !== null) {
                foreach (array_slice($rows, 1) as $offset => $cells) {
                    $value = $cells[$dateColumn] ?? null;
                    if ((is_int($value) || is_float($value)) && ExcelDate::isDateTime($sheet->getCell([$dateColumn + 1, $offset + 2]))) {
                        $excelDates[$offset] = FixedAssetSpreadsheetValues::excelDate($value);
                    }
                }
            }
            $workbook->disconnectWorksheets();
        } catch (\Throwable $e) {
            throw new AsabException('IMPORT_FILE_UNREADABLE', 'The file content does not match a supported spreadsheet.', 'محتوى الملف لا يطابق صيغة جدول مدعومة.', 422);
        }
        if (count($rows) < 2) throw new AsabException('IMPORT_EMPTY', 'The file must include headers and data rows.', 'يجب أن يحتوي الملف على عناوين وصفوف بيانات.', 422);
        $headers = array_map(fn ($v) => trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $v)), array_shift($rows));
        return [$headers, array_values($rows), $excelDates];
    }

    private function normalizeRow(array $cells, array $map, Collection $branches, string $companyId, ?string $excelDate): array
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
            if ($matches->count() === 1 && Branch::where('asab_company_id', $companyId)
                ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($branchValue)])->count() === 1) {
                $branch = $matches->first();
            }
        }
        $cost = FixedAssetSpreadsheetValues::halalas((string) $get('cost'));
        $life = trim((string) ($get('usefulLife') ?? ''));
        $usefulLife = FixedAssetSpreadsheetValues::usefulLife($life);
        $rawDate = trim((string) $get('purchasedAt'));
        $purchaseDate = FixedAssetSpreadsheetValues::date($excelDate ?? $rawDate);
        if ($name === '') $errors[] = ['code' => 'NAME_REQUIRED', 'messageAr' => 'اسم الأصل مطلوب.', 'message' => 'Asset name is required.'];
        if ($category === null) $errors[] = ['code' => 'CATEGORY_INVALID', 'messageAr' => 'الفئة غير معروفة.', 'message' => 'Category is not recognized.'];
        if (! $branch) $errors[] = ['code' => 'BRANCH_INVALID', 'messageAr' => 'اختر فرعاً مسنداً من قائمة الفروع.', 'message' => 'Select an assigned branch.'];
        if ($cost === null) $errors[] = ['code' => 'COST_INVALID', 'messageAr' => 'التكلفة بالريال غير صالحة أو خارج النطاق.', 'message' => 'The SAR amount is invalid or out of range.'];
        if ($life !== '' && $usefulLife === null) $errors[] = ['code' => 'USEFUL_LIFE_INVALID', 'messageAr' => 'العمر الافتراضي غير مدعوم.', 'message' => 'Useful life is not supported.'];
        if ($rawDate !== '' && $purchaseDate === null) $errors[] = ['code' => 'PURCHASE_DATE_INVALID', 'messageAr' => 'تاريخ الشراء غير صالح أو خارج النطاق.', 'message' => 'The purchase date is invalid or out of range.'];
        $serial = trim((string) $get('serial'));
        $serial = $serial === '' ? null : $serial;
        $invNum = trim((string) $get('invNum'));
        $custodian = trim((string) $get('custodian'));
        $notes = trim((string) $get('notes'));
        foreach (['name' => [$name, 200], 'serial' => [$serial ?? '', 64], 'invoice' => [$invNum, 64], 'custodian' => [$custodian, 200], 'notes' => [$notes, 16383]] as $field => [$value, $limit]) {
            if (mb_strlen($value) > $limit) {
                $errors[] = ['code' => 'FIELD_TOO_LONG', 'field' => $field, 'messageAr' => 'يتجاوز الحقل الحد المسموح.', 'message' => 'A field exceeds its maximum length.'];
            }
        }
        if ($branch && $serial !== null && $this->serialQuery($companyId, $serial)->exists()) {
            $errors[] = $this->duplicateSerialError();
        }

        return [
            'asset' => [
                'name' => $branch ? $name : '',
                'category' => $branch ? $category : null,
                'branchId' => $branch?->id,
                'branchName' => $branch?->name,
                'invNum' => $branch ? ($invNum ?: null) : null,
                'serial' => $branch ? $serial : null,
                'costHalalas' => $branch ? $cost : null,
                'usefulLifeMonths' => $branch ? $usefulLife : null,
                'custodian' => $branch ? ($custodian ?: null) : null,
                'notes' => $branch ? ($notes ?: null) : null,
                'purchaseDate' => $branch ? $purchaseDate : null,
            ],
            'errors' => $errors,
        ];
    }

    private function authorizedBranches(string $companyId): Collection
    {
        $ids = app(TenantBranchResolver::class)->legacyBranchIds(app(TenantContext::class));
        return Branch::where('asab_company_id', $companyId)
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->orderBy('name')->get(['id', 'name', 'asab_company_id']);
    }

    private function serialQuery(string $companyId, string $serial): Builder
    {
        return Asset::where('company_id', $companyId)->where('serial', $serial);
    }

    private function assertBranchIsAuthorized(?string $branchId, Collection $branches): void
    {
        if (! $branches->contains(fn (Branch $branch) => (string) $branch->id === $branchId)) {
            throw (new ModelNotFoundException)->setModel(Branch::class);
        }
    }

    private function importCompany(Request $request): string
    {
        $ctx = app(TenantContext::class);
        if ($ctx->roleKey === 'head' && ! $ctx->isAdmin) {
            throw new AsabException('ROLE_FORBIDDEN', 'Head accountant has read-only access to fixed assets.', 'رئيس الحسابات يملك صلاحية قراءة فقط على الأصول الثابتة.', 403);
        }
        $companyId = $request->user()->company_id;
        if (! $companyId || $companyId !== $ctx->companyId) {
            throw (new ModelNotFoundException)->setModel(AsabCompany::class);
        }

        return $companyId;
    }

    private function assertCurrentGrant(AsabUser $actor, string $companyId): void
    {
        $ctx = app(TenantContext::class);
        $user = AsabUser::whereKey($actor->id)->where('company_id', $companyId)->where('status', 'active')->firstOrFail();
        $role = $user->roleAssignments()->oldest()->orderBy('id')->first();
        $scopeMatches = match ($ctx->scope) {
            'branch' => ($role?->branch_ids ?? []) === $ctx->branchIds,
            'restaurant' => ($role?->restaurant_ids ?? []) === $ctx->restaurantIds,
            'brand' => ($role?->brand_ids ?? []) === $ctx->brandIds && ($role?->restaurant_ids ?? []) === $ctx->restaurantIds,
            'all' => true,
            default => false,
        };
        if ($role?->role_key !== $ctx->roleKey || $role?->scope !== $ctx->scope || ! $scopeMatches
            || (! $ctx->isAdmin && ! CompanyUser::where('company_id', $companyId)->where('user_id', $user->id)->where('status', 'active')->exists())) {
            throw (new ModelNotFoundException)->setModel(FixedAssetImportBatch::class);
        }
    }

    private function invalidRow(string $rowId, array $errors): AsabException
    {
        return new AsabException('IMPORT_ROW_INVALID', 'A selected row failed server validation.', 'صف محدد لم يجتز التحقق من الخادم.', 422, ['rowId' => $rowId, 'errors' => $errors]);
    }

    private function selectionChanged(): AsabException
    {
        return new AsabException('IMPORT_SELECTION_CHANGED', 'The selected rows do not match the confirmed import.', 'الصفوف المحددة لا تطابق دفعة الاستيراد المؤكدة.', 409);
    }

    private function duplicateSerialError(): array
    {
        return ['code' => 'SERIAL_DUPLICATE', 'messageAr' => 'الرقم التسلسلي مسجل مسبقاً.', 'message' => 'Serial number already exists.'];
    }

    private function duplicateFile(): AsabException
    {
        return new AsabException('IMPORT_DUPLICATE_FILE', 'A new preview is unavailable for this file.', 'لا يمكن إنشاء معاينة جديدة لهذا الملف.', 409);
    }
}
