<?php

namespace Modules\FixedAssets\Http\Controllers;

use App\Http\Controllers\BaseController;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Admin\Models\Asset;
use Modules\Admin\Services\AssetSequence;
use Modules\Admin\Support\AssetSerialConflict;
use Modules\BranchManagers\Models\BranchManager;
use Modules\FixedAssets\Enums\AssetStatus;
use Modules\FixedAssets\Models\AssetType;
use Modules\FixedAssets\Models\Attachment;
use Modules\FixedAssets\Models\FixedAsset;
use Modules\FixedAssets\Services\AssetZoneService;
use Modules\FixedAssets\Services\FixedAssetCompanyResolver;

/**
 * Mobile register of the DASHBOARD-owned assets of the manager's branch
 * (meeting 2026-07-30: Excel-uploaded assets — Serial/Zone/Category/Total —
 * never appeared in the app because they live in asab_assets, not
 * fixed_assets). Read-only projection; ids share the legacy branches.id key
 * space so no translation is needed.
 */
class AssetRegisterController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $manager = auth()->user();

        if (! $manager || ! $manager->branch_id) {
            return $this->errorResponse('Branch not assigned', 400);
        }

        // withoutGlobalScope: the mobile request has no asab tenant context;
        // branch_id is the tenant boundary here and must never be dropped.
        $assets = Asset::withoutGlobalScope('tenant')
            ->where('branch_id', $manager->branch_id)
            ->when($request->input('search'), function ($q, $search) {
                $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")
                    ->orWhere('public_id', 'like', "%{$search}%")
                    ->orWhere('serial', 'like', "%{$search}%"));
            })
            ->orderBy('name')
            ->paginate($request->integer('per_page', 15));

        $assets->getCollection()->transform(fn (Asset $a) => [
            'id' => $a->id,
            'public_id' => $a->public_id ?? '',
            'name' => $a->name ?? '',
            'category' => $a->category ?? '',
            'serial' => $a->serial ?? '',
            'zone' => $a->zone ?? '',
            'quantity' => (int) ($a->quantity ?? 1),
            'qty_excellent' => (int) ($a->qty_excellent ?? 0),
            'qty_maintenance' => (int) ($a->qty_maintenance ?? 0),
            'qty_problem' => (int) ($a->qty_problem ?? 0),
            'custodian' => $a->custodian ?? '',
            'status' => $a->status ?? '',
            // asab_assets stores halalas — the mobile world speaks SAR.
            'cost' => round(((int) $a->cost) / 100, 2),
            'book_value' => round(((int) $a->book_value) / 100, 2),
            'received_at' => $a->received_at?->format('Y-m-d H:i:s'),
        ]);

        return $this->paginatedResponse($assets, 'Branch asset register retrieved successfully');
    }

    /**
     * Branch Manager submission of an existing branch asset with photo + invoice
     * evidence (FA-11). Creates asab_assets in pending_accountant + FixedAsset +
     * 2 attachments so the assigned Accountant can review and confirm.
     */
    public function store(Request $request, AssetZoneService $zones): JsonResponse
    {
        /** @var BranchManager|null $manager */
        $manager = auth()->user();
        if (! $manager || ! $manager->branch_id) {
            return $this->errorResponse('Branch not assigned', 400);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'category' => ['nullable', 'string', 'max:32'],
            'assignedZoneId' => ['nullable', 'uuid'],
            'assetTypeId' => ['nullable', 'uuid'],
            'costHalalas' => ['nullable', 'integer', 'min:0'],
            'cost' => ['nullable', 'numeric', 'min:0'],
            'quantity' => ['nullable', 'integer', 'min:1'],
            'condition' => ['nullable', 'string', 'in:excellent,maintenance,problem,need_attention'],
            'invNum' => ['nullable', 'string', 'max:64'],
            'serial' => ['nullable', 'string', 'max:64'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'assetImage' => ['required', 'file', 'image', 'max:10240'],
            'invoiceImage' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
        ]);

        if (! empty($data['assetTypeId'])) {
            $typeOk = AssetType::query()
                ->where('id', $data['assetTypeId'])
                ->where('is_active', true)
                ->exists();
            if (! $typeOk) {
                return $this->errorResponse('Selected asset type is not valid.', 422);
            }
        }

        $companyId = FixedAssetCompanyResolver::forBranch($manager->branch_id);
        if ($companyId === null) {
            return $this->errorResponse('Branch is not linked to a company.', 422);
        }

        $serial = trim((string) ($data['serial'] ?? ''));
        $serial = $serial === '' ? null : $serial;

        $hasDocumentedCost = (array_key_exists('costHalalas', $data) && $data['costHalalas'] !== null)
            || (array_key_exists('cost', $data) && $data['cost'] !== null);

        $costHalalas = (array_key_exists('costHalalas', $data) && $data['costHalalas'] !== null)
            ? (int) $data['costHalalas']
            : ((array_key_exists('cost', $data) && $data['cost'] !== null) ? (int) round(((float) $data['cost']) * 100) : 0);

        $quantity = max(1, (int) ($data['quantity'] ?? 1));
        $condition = (string) ($data['condition'] ?? 'excellent');
        $qtyExcellent = $condition === 'excellent' ? $quantity : 0;
        $qtyMaintenance = in_array($condition, ['maintenance', 'need_attention'], true) ? $quantity : 0;
        $qtyProblem = $condition === 'problem' ? $quantity : 0;
        $fixedStatus = match ($condition) {
            'problem' => AssetStatus::PROBLEM,
            'maintenance', 'need_attention' => AssetStatus::NEED_ATTENTION,
            default => AssetStatus::EXCELLENT,
        };

        $storedPaths = [];
        try {
            $result = DB::transaction(function () use ($request, $data, $manager, $companyId, $serial, $costHalalas, $hasDocumentedCost, $quantity, $qtyExcellent, $qtyMaintenance, $qtyProblem, $fixedStatus, $zones, &$storedPaths) {
                // Serialize same-company registrations, including the empty
                // sequence case where no asset row exists yet to lock.
                $company = DB::table('asab_companies')->where('id', $companyId)->lockForUpdate()->first(['id']);
                if ($company === null) {
                    throw ValidationException::withMessages([
                        'branch' => 'The branch company is no longer available.',
                    ]);
                }

                if (! empty($data['assignedZoneId']) && ! $zones->lockActiveZone($manager->branch_id, $data['assignedZoneId'])) {
                    abort(422, 'Selected zone is not valid for this branch.');
                }

                if ($serial !== null && Asset::withoutGlobalScope('tenant')
                    ->where('company_id', $companyId)
                    ->where('serial', $serial)
                    ->lockForUpdate()
                    ->first(['id'])) {
                    throw ValidationException::withMessages([
                        'serial' => 'The serial number is already registered within this company.',
                    ]);
                }

                $assetPhotoPath = $request->file('assetImage')->store('fixed-assets/assets', 'local');
                $storedPaths[] = $assetPhotoPath;
                $invoicePath = $request->file('invoiceImage')->store('fixed-assets/invoices', 'local');
                $storedPaths[] = $invoicePath;

                $asset = AssetSequence::createOne($companyId, fn (string $publicId) => Asset::withoutGlobalScope('tenant')->create([
                    'company_id' => $companyId,
                    'public_id' => $publicId,
                    'name' => $data['name'],
                    'category' => $data['category'] ?? 'other',
                    'branch_id' => $manager->branch_id,
                    'cost' => $costHalalas,
                    'original_value_documented' => $hasDocumentedCost,
                    'book_value' => $costHalalas,
                    'useful_life_months' => 60,
                    'quantity' => $quantity,
                    'qty_excellent' => $qtyExcellent,
                    'qty_maintenance' => $qtyMaintenance,
                    'qty_problem' => $qtyProblem,
                    'case_type' => 'branch_upload',
                    'status' => 'pending_accountant',
                    'inv_num' => $data['invNum'] ?? null,
                    'serial' => $serial,
                    'submitted_by_id' => $manager->id,
                    'received_by_id' => $manager->id,
                    'received_at' => now(),
                    'custodian' => $manager->name ?? null,
                    'notes' => $data['notes'] ?? null,
                    'purchased_at' => now(),
                ]));

                $fixedAsset = FixedAsset::create([
                    'asab_asset_id' => $asset->id,
                    'company_id' => $companyId,
                    'name' => $asset->name,
                    'code' => $asset->public_id,
                    'image' => $assetPhotoPath,
                    'branch_id' => $manager->branch_id,
                    'zone_id' => $data['assignedZoneId'] ?? null,
                    'asset_type_id' => $data['assetTypeId'] ?? null,
                    'assigned_to_type' => BranchManager::class,
                    'assigned_to_id' => $manager->id,
                    'status' => $fixedStatus,
                    'value' => round($costHalalas / 100, 2),
                    'acquired_at' => now(),
                    'custody_started_at' => now(),
                    'last_updated_at' => now(),
                ]);

                $assetFile = $request->file('assetImage');
                $invoiceFile = $request->file('invoiceImage');

                Attachment::create([
                    'attachable_type' => FixedAsset::class,
                    'attachable_id' => $fixedAsset->id,
                    'kind' => 'asset_photo',
                    'file_name' => $assetFile->getClientOriginalName(),
                    'file_type' => $assetFile->getClientMimeType(),
                    'file_size' => $assetFile->getSize(),
                    'path' => $assetPhotoPath,
                    'uploaded_by_id' => $manager->id,
                    'uploaded_at' => now(),
                ]);

                Attachment::create([
                    'attachable_type' => FixedAsset::class,
                    'attachable_id' => $fixedAsset->id,
                    'kind' => 'invoice',
                    'file_name' => $invoiceFile->getClientOriginalName(),
                    'file_type' => $invoiceFile->getClientMimeType(),
                    'file_size' => $invoiceFile->getSize(),
                    'path' => $invoicePath,
                    'uploaded_by_id' => $manager->id,
                    'uploaded_at' => now(),
                ]);

                return [
                    'id' => $asset->id,
                    'publicId' => $asset->public_id,
                    'fixedAssetId' => $fixedAsset->id,
                    'status' => $asset->status,
                    'caseType' => $asset->case_type,
                    'costHalalas' => $costHalalas,
                    'attachments' => [
                        ['kind' => 'asset_photo', 'path' => $assetPhotoPath],
                        ['kind' => 'invoice', 'path' => $invoicePath],
                    ],
                ];
            });
        } catch (QueryException $e) {
            foreach ($storedPaths as $p) {
                if ($p) {
                    Storage::disk('local')->delete($p);
                }
            }

            if ($serial !== null && AssetSerialConflict::matches($e)) {
                throw ValidationException::withMessages([
                    'serial' => 'The serial number is already registered within this company.',
                ]);
            }

            throw $e;
        } catch (\Throwable $e) {
            foreach ($storedPaths as $p) {
                if ($p) {
                    Storage::disk('local')->delete($p);
                }
            }
            throw $e;
        }

        return $this->createdResponse($result, 'Branch asset submitted for accountant review');
    }

}
