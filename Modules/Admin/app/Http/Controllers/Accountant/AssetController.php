<?php

namespace Modules\Admin\Http\Controllers\Accountant;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Http\Controllers\AsabController;
use Modules\Admin\Models\Asset;
use Modules\Admin\Models\AssetDraft;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\Operation;
use Modules\Admin\Services\AssetDraftService;
use Modules\Admin\Services\FixedAssetRegisterFilters;
use Modules\Admin\Services\AssetSequence;
use Modules\Admin\Services\RealtimeBroadcaster;
use Modules\Admin\Support\AssetEnums;
use Modules\Admin\Support\AssetSerialConflict;

/**
 * Fixed-assets register (SRS §4.2) and the expense→asset drafts panel (ACC-2.6).
 */
class AssetController extends AsabController
{
    /** branch_id → name, resolved once per request (assets reference mobile branches). */
    private array $branchNames = [];

    public function __construct(private readonly AssetDraftService $drafts) {}

    /**
     * GET /assets — the register: KPI tiles (`meta.summary`), category pills and
     * search, plus the pending drafts panel (`meta.drafts`).
     */
    public function index(Request $request): JsonResponse
    {
        return $this->run(function () use ($request) {
            $request->validate([
                'search' => 'sometimes|string|max:120',
                'category' => 'sometimes|string|max:64',
                'status' => 'sometimes|string|max:24',
                'branchId' => 'sometimes|string',
                'brandId' => 'sometimes|string',
                'year' => 'sometimes|integer|min:1900|max:2100',
                'page' => 'sometimes|integer|min:1',
                'pageSize' => 'sometimes|integer|min:1|max:100',
            ]);

            $q = app(FixedAssetRegisterFilters::class)->apply(
                $this->scopeToAssignedBranches(Asset::query()->with('custodyTransfers')),
                $request->only(['status', 'category', 'brandId', 'branchId', 'year', 'search']),
            );

            $branchReport = $this->branchReport(clone $q);

            $p = $q->orderByDesc('created_at')->orderByDesc('id')->paginate(
                min((int) $request->query('pageSize', 20), 100), ['*'], 'page', (int) $request->query('page', 1),
            );

            $this->primeBranchNames($p->items());

            return $this->paginated($p, array_map([$this, 'present'], $p->items()), [
                'summary' => $this->summary() + $this->documentedValueSummary($branchReport),
                'drafts' => $this->visibleDrafts($request)->map([$this->drafts, 'present'])->all(),
                'branches' => $this->assignedBranchesList($request),
                'brands' => $this->assignedBrandsList($request),
                'branchReport' => $branchReport,
            ]);
        });
    }

    public function store(
        Request $request,
        RealtimeBroadcaster $rt,
        \Modules\Admin\Listeners\BridgeAssetToBranchReceipt $bridge,
    ): JsonResponse {
        return $this->run(function () use ($request, $rt, $bridge) {
            $this->assertCanWriteAssets();
            $data = $request->validate([
                'name' => 'required|string|max:200',
                'category' => 'required|string|max:32',
                'branchId' => 'required|string',
                'invNum' => 'nullable|string|max:64',
                'serial' => 'nullable|string|max:64',
                'purchaseDate' => 'sometimes|nullable|date',
                // 'cost' is the canonical field; 'priceHalalas' is the doc alias — accept either.
                'cost' => 'required_without:priceHalalas|integer|min:0',
                'priceHalalas' => 'required_without:cost|integer|min:0',
                'usefulLifeMonths' => ['sometimes', 'nullable', 'integer', AssetEnums::usefulLifeRule()],
                'custodian' => 'nullable|string|max:200',
                'notes' => 'nullable|string',
            ]);
            $this->assertBranchAssigned($data['branchId']);
            $cost = $data['cost'] ?? $data['priceHalalas'];
            $companyId = $request->user()->company_id;
            $serial = trim((string) ($data['serial'] ?? ''));
            $serial = $serial === '' ? null : $serial;

            try {
                [$asset, $receipt] = DB::transaction(function () use ($data, $cost, $companyId, $serial, $request, $bridge) {
                    AsabCompany::whereKey($companyId)->lockForUpdate()->firstOrFail();
                    if ($serial !== null && Asset::withoutGlobalScope('tenant')->where('company_id', $companyId)->where('serial', $serial)->exists()) {
                        throw ValidationException::withMessages(['serial' => 'The serial number is already registered within this company.']);
                    }

                    $asset = AssetSequence::createOne($companyId, fn (string $publicId) => Asset::create([
                    'company_id' => $companyId,
                    'public_id' => $publicId,
                    'name' => $data['name'],
                    'category' => $data['category'],
                    'branch_id' => $data['branchId'],
                    'inv_num' => $data['invNum'] ?? null,
                    'serial' => $serial,
                    'cost' => $cost,
                    'original_value_documented' => true,
                    'book_value' => $cost,
                    'useful_life_months' => $data['usefulLifeMonths'] ?? 60,
                    'case_type' => 'acc_register',
                    'status' => 'pending_branch',
                    'custodian' => $data['custodian'] ?? null,
                    'notes' => $data['notes'] ?? null,
                    'submitted_by_id' => $request->user()->id,
                    'purchased_at' => $data['purchaseDate'] ?? now(),
                    ]));

                    $receipt = $bridge->createPendingReceiptForAsset($asset);
                    if ($asset->branch_id !== null && $receipt === null) {
                        throw new \RuntimeException('Failed to create branch pending receipt.');
                    }

                    return [$asset, $receipt];
                });
            } catch (QueryException $exception) {
                if (! AssetSerialConflict::matches($exception)) {
                    throw $exception;
                }

                throw ValidationException::withMessages(['serial' => 'The serial number is already registered within this company.']);
            }

            $rt->assetConfirmationNeeded($asset);
            if ($receipt !== null) {
                $bridge->notifyBranchManager($asset, $receipt);
            }

            return $this->created($this->present($asset));
        });
    }

    public function confirm(string $id): JsonResponse
    {
        return $this->run(function () use ($id) {
            $this->assertCanWriteAssets();

            $asset = DB::transaction(function () use ($id) {
                $asset = $this->scopeToAssignedBranches(Asset::query())->lockForUpdate()->findOrFail($id);

                if ($asset->status === 'confirmed') {
                    return $asset;
                }

                if ($asset->status !== 'pending_accountant') {
                    throw new AsabException(
                        'INVALID_STATUS_TRANSITION',
                        'Asset must be received by the branch before accountant confirmation.',
                        'يجب استلام الأصل من الفرع أولاً قبل التأكيد الإداري.',
                        422,
                        ['status' => $asset->status],
                    );
                }

                $asset->assertHasVerifiedBranchReceiptForConfirmation();

                $asset->update(['status' => 'confirmed']);

                return $asset->fresh();
            });

            return $this->ok($this->present($asset));
        });
    }

    public function drafts(Request $request): JsonResponse
    {
        return $this->run(fn () => $this->listResponse(
            $this->visibleDrafts($request)->map([$this->drafts, 'present'])->all(),
        ));
    }

    public function confirmDraft(Request $request, string $draftId): JsonResponse
    {
        return $this->run(function () use ($request, $draftId) {
            $this->assertCanWriteAssets();
            $created = $this->drafts->confirm($this->findDraft($request, $draftId));

            return $this->created(['createdAssets' => array_map([$this, 'present'], $created)]);
        });
    }

    public function discardDraft(Request $request, string $draftId): JsonResponse
    {
        return $this->run(function () use ($request, $draftId) {
            $this->assertCanWriteAssets();
            $this->drafts->discard($this->findDraft($request, $draftId));

            return $this->noContent();
        });
    }

    private function assertCanWriteAssets(): void
    {
        $ctx = app(\Modules\Admin\Support\TenantContext::class);
        if (! $ctx->isAdmin && $ctx->roleKey !== 'accountant') {
            throw new AsabException(
                'ROLE_FORBIDDEN',
                $ctx->roleKey === 'head'
                    ? 'Head accountant has read-only access to fixed assets.'
                    : 'Only an authorized accountant may modify fixed assets.',
                $ctx->roleKey === 'head'
                    ? 'رئيس الحسابات يملك صلاحية قراءة فقط على الأصول الثابتة.'
                    : 'غير مصرح بتعديل الأصول الثابتة.',
                403,
            );
        }
    }

    /** @return array<int, array{id: string, name: string, brandId: ?string}> */
    private function assignedBranchesList(Request $request): array
    {
        $branchIds = app(\Modules\Admin\Services\TenantBranchResolver::class)
            ->legacyBranchIds(app(\Modules\Admin\Support\TenantContext::class));

        $query = \Modules\Branch\Models\Branch::query()->orderBy('name');
        if ($branchIds !== null) {
            $query->whereIn('id', $branchIds);
        } elseif ($companyId = $request->user()?->company_id) {
            $query->where('asab_company_id', $companyId);
        }

        return $query->get(['id', 'name', 'asab_brand_id'])
            ->map(fn ($b) => [
                'id' => (string) $b->id,
                'name' => (string) $b->name,
                'brandId' => $b->asab_brand_id ? (string) $b->asab_brand_id : null,
            ])
            ->all();
    }

    /** @return array<int, array{id: string, name: string}> */
    private function assignedBrandsList(Request $request): array
    {
        $brandIds = collect($this->assignedBranchesList($request))
            ->pluck('brandId')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($brandIds === []) {
            return [];
        }

        return \Modules\Admin\Models\AsabBrand::query()
            ->whereIn('id', $brandIds)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($b) => ['id' => (string) $b->id, 'name' => (string) $b->name])
            ->all();
    }

    /**
     * Authoritative scoped counts and totals per branch across all matching records.
     *
     * @return array<int, array{branchId: ?string, branchName: string, count: int, totalCostHalalas: ?int, totalBookHalalas: int, undocumentedCount: int}>
     */
    private function branchReport(\Illuminate\Database\Eloquent\Builder $query): array
    {
        $documented = Asset::DOCUMENTED_ORIGINAL_VALUE_SQL;
        $rows = $query->selectRaw("branch_id, COUNT(*) as cnt, SUM($documented) as total_cost, COALESCE(SUM(book_value), 0) as total_book, COUNT(*) - COUNT($documented) as undocumented_count")
            ->groupBy('branch_id')
            ->get();

        $branchIds = $rows->pluck('branch_id')->filter()->unique()->all();
        $names = $branchIds !== []
            ? \Modules\Branch\Models\Branch::whereIn('id', $branchIds)->pluck('name', 'id')->all()
            : [];

        return $rows->map(fn ($row) => [
            'branchId' => $row->branch_id ? (string) $row->branch_id : null,
            'branchName' => $row->branch_id ? (string) ($names[$row->branch_id] ?? $row->branch_id) : 'غير معين لفرع',
            'count' => (int) $row->cnt,
            'totalCostHalalas' => $row->total_cost === null ? null : (int) $row->total_cost,
            'totalBookHalalas' => (int) $row->total_book,
            'undocumentedCount' => (int) $row->undocumented_count,
        ])->values()->all();
    }

    private function documentedValueSummary(array $branchReport): array
    {
        $totals = array_filter(array_column($branchReport, 'totalCostHalalas'), fn ($total) => $total !== null);

        return [
            'documentedOriginalValueTotalHalalas' => $totals === [] ? null : array_sum($totals),
            'undocumentedCount' => array_sum(array_column($branchReport, 'undocumentedCount')),
        ];
    }

    /** @return array<string, int> the register's KPI tiles */
    private function summary(): array
    {
        $tile = fn (callable $filter) => $filter($this->scopeToAssignedBranches(Asset::query()))->count();

        return [
            'pendingAccountant' => $tile(fn ($q) => $q->where('status', 'pending_accountant')),
            'pendingBranch' => $tile(fn ($q) => $q->where('status', 'pending_branch')),
            'confirmed' => $tile(fn ($q) => $q->where('status', 'confirmed')),
            'active' => $tile(fn ($q) => $q->where('status', 'active')),
            'maintenance' => $tile(fn ($q) => $q->where('status', 'maintenance')),
            'retired' => $tile(fn ($q) => $q->where('status', 'retired')),
            'total' => $tile(fn ($q) => $q),
            'bookValueTotal' => (int) $this->scopeToAssignedBranches(Asset::query())->sum('book_value'),
        ];
    }

    /** Pending drafts of the caller's company, filtered to their branch scope. */
    private function visibleDrafts(Request $request): \Illuminate\Support\Collection
    {
        $branchIds = $this->assignedBranchIds();

        return AssetDraft::where('company_id', $request->user()->company_id)
            ->where('status', 'draft')->orderByDesc('created_at')->limit(100)->get()
            ->filter(fn (AssetDraft $d) => $this->draftInScope($d, $branchIds) && $this->sourceInvoiceInScope($d))
            ->values();
    }

    /**
     * Company-scoped draft lookup; out-of-scope drafts read as absent (404).
     * Any status resolves — the lifecycle guard belongs to AssetDraftService, so
     * a confirmed draft answers 409 «تم تأكيد المسودة مسبقاً», not 404.
     */
    private function findDraft(Request $request, string $draftId): AssetDraft
    {
        $draft = AssetDraft::where('company_id', $request->user()->company_id)
            ->where(fn ($q) => $q->where('draft_id', $draftId)->orWhere('id', $draftId))
            ->firstOrFail();

        if (! $this->draftInScope($draft, $this->assignedBranchIds()) || ! $this->sourceInvoiceInScope($draft)) {
            throw (new ModelNotFoundException)->setModel(AssetDraft::class);
        }

        return $draft;
    }

    /** Every target branch and the source invoice must be within the caller's scope. */
    private function draftInScope(AssetDraft $draft, ?array $branchIds): bool
    {
        $targets = array_values(array_unique(array_map('strval', $draft->target_branches ?? [])));
        return $targets !== [] && ($branchIds === null || array_diff($targets, $branchIds) === []);
    }

    private function sourceInvoiceInScope(AssetDraft $draft): bool
    {
        if ($draft->expense_op_id === null) return false;
        return $this->scopeToAssignedBranches(Operation::query())->whereKey($draft->expense_op_id)->exists();
    }

    private function primeBranchNames(array $assets): void
    {
        $ids = array_filter(array_unique(array_map(fn (Asset $a) => $a->branch_id, $assets)));
        $missing = array_diff($ids, array_keys($this->branchNames));
        if ($missing !== []) {
            $found = \Modules\Branch\Models\Branch::whereIn('id', $missing)->pluck('name', 'id')->all();
            foreach ($missing as $id) {
                $this->branchNames[$id] = $found[$id] ?? null;
            }
        }
    }

    private function branchName(?string $id): ?string
    {
        if ($id === null) {
            return null;
        }
        if (! array_key_exists($id, $this->branchNames)) {
            $this->branchNames[$id] = \Modules\Branch\Models\Branch::whereKey($id)->value('name');
        }

        return $this->branchNames[$id];
    }

    public function attachments(string $id): JsonResponse
    {
        return $this->run(function () use ($id) {
            $asset = $this->scopeToAssignedBranches(Asset::query())->findOrFail($id);
            $items = $this->resolveAssetAttachments($asset);

            return $this->listResponse(array_map(fn ($att) => [
                'id' => $att['id'],
                'kind' => $att['kind'],
                'fileName' => $att['fileName'],
                'fileType' => $att['fileType'],
                'fileSize' => $att['fileSize'],
                'uploadedAt' => $att['uploadedAt'],
                'downloadUrl' => "/accountant/assets/{$asset->id}/attachments/{$att['id']}/download",
            ], $items));
        });
    }

    public function downloadAttachment(string $id, string $attachmentId)
    {
        $asset = $this->scopeToAssignedBranches(Asset::query())->findOrFail($id);
        $items = $this->resolveAssetAttachments($asset);
        $found = collect($items)->firstWhere('id', $attachmentId);
        $diskName = $found ? \Modules\FixedAssets\Services\FixedAssetMediaService::resolveDisk($found['path']) : null;

        if (! $found || $diskName === null) {
            abort(404, 'Attachment not found');
        }

        return \Illuminate\Support\Facades\Storage::disk($diskName)->response(
            $found['path'],
            $found['fileName'],
            ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'],
        );
    }

    /** @return array<int, array{id: string, kind: string, fileName: string, fileType: ?string, fileSize: ?int, uploadedAt: ?string, path: string}> */
    private function resolveAssetAttachments(Asset $asset): array
    {
        $fixedAsset = \Modules\FixedAssets\Models\FixedAsset::query()
            ->where('asab_asset_id', $asset->id)
            ->first();

        if (! $fixedAsset) {
            $receipt = \Modules\FixedAssets\Models\PendingReceipt::query()
                ->where('asab_asset_id', $asset->id)
                ->first();
            if ($receipt) {
                $receiveItem = \Modules\FixedAssets\Models\ReceiveItem::query()
                    ->where('pending_receipt_id', $receipt->id)
                    ->first();
                $fixedAsset = $receiveItem?->fixedAsset;
            }
        }

        if (! $fixedAsset) {
            return [];
        }

        $rows = \Modules\FixedAssets\Models\Attachment::query()
            ->where('attachable_type', \Modules\FixedAssets\Models\FixedAsset::class)
            ->where('attachable_id', $fixedAsset->id)
            ->orderBy('created_at')
            ->get()
            ->map(fn ($a) => [
                'id' => (string) $a->id,
                'kind' => (string) $a->kind,
                'fileName' => (string) $a->file_name,
                'fileType' => $a->file_type,
                'fileSize' => $a->file_size,
                'uploadedAt' => optional($a->uploaded_at ?? $a->created_at)->toIso8601String(),
                'path' => (string) $a->path,
            ])
            ->all();

        $receiveItem = \Modules\FixedAssets\Models\ReceiveItem::query()
            ->where('fixed_asset_id', $fixedAsset->id)
            ->first();

        if ($receiveItem && $receiveItem->image_path && ! collect($rows)->contains(fn ($r) => $r['path'] === $receiveItem->image_path)) {
            $rows[] = [
                'id' => (string) $receiveItem->id,
                'kind' => 'receipt_photo',
                'fileName' => basename($receiveItem->image_path),
                'fileType' => 'image/jpeg',
                'fileSize' => null,
                'uploadedAt' => optional($receiveItem->created_at)->toIso8601String(),
                'path' => (string) $receiveItem->image_path,
            ];
        }

        return $rows;
    }

    public function present(Asset $a): array
    {
        $cost = $a->documentedOriginalValueHalalas();

        return [
            'id' => $a->id,
            'publicId' => $a->public_id,
            'name' => $a->name,
            'category' => $a->category,
            'categoryLabelAr' => AssetEnums::categoryLabelAr($a->category),
            'branchId' => $a->branch_id,
            'branchName' => $this->branchName($a->branch_id),
            'cost' => $cost,
            'priceHalalas' => $cost,
            // The register reads `costHalalas` when present and otherwise prints
            // `cost` verbatim, so the cost column rendered 100× too large beside
            // a correct book value (which does have its halalas alias).
            'costHalalas' => $cost,
            'originalValueDocumented' => $cost !== null,
            'originalValueHalalas' => $cost,
            'bookValue' => $a->book_value,
            'bookValueHalalas' => $a->book_value,
            'usefulLifeMonths' => $a->useful_life_months,
            'caseType' => $a->case_type,
            'status' => $a->status,
            'statusLabelAr' => AssetEnums::statusLabelAr($a->status),
            'invNum' => $a->inv_num,
            'serial' => $a->serial,
            'purchaseDate' => optional($a->purchased_at)->toIso8601String(),
            'receivedById' => $a->received_by_id,
            'receivedAt' => optional($a->received_at)->toIso8601String(),
            'custodian' => $a->custodian,
            'custodianId' => $a->custodian_employee_id,
            'history' => $a->custodyTransfers
                ->map(fn ($transfer) => [
                    'id' => $transfer->id,
                    'fromEmployeeId' => $transfer->from_employee_id,
                    'toEmployeeId' => $transfer->to_employee_id,
                    'fromBranchId' => $transfer->from_branch_id,
                    'toBranchId' => $transfer->to_branch_id,
                    'from' => $transfer->from_name,
                    'to' => $transfer->to_name,
                    'note' => $transfer->reason,
                    'by' => $transfer->actor_id,
                    'actorName' => $transfer->actor_name,
                    'date' => $transfer->transferred_at?->toIso8601String(),
                ])->all(),
            'notes' => $a->notes,
        ];
    }
}
