<?php

namespace Modules\Admin\Http\Controllers\Accountant;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Http\Controllers\AsabController;
use Modules\Admin\Models\Asset;
use Modules\Admin\Models\AssetCustodyTransfer;
use Modules\Admin\Models\Employee;
use Modules\Admin\Support\TenantContext;
use Modules\Branch\Models\Branch;
use Modules\FixedAssets\Enums\TimelineEventType;
use Modules\FixedAssets\Services\TimelineService;

class AssetCustodyTransferController extends AsabController
{
    public function store(Request $request, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $context = app(TenantContext::class);
            if ($context->roleKey !== 'accountant' && ! $context->isAdmin) {
                throw new AsabException('ROLE_FORBIDDEN', 'Only an authorized accountant may transfer custody.', 'غير مصرح بنقل العهدة.', 403);
            }
            $data = $request->validate([
                'fromEmployeeId' => 'present|nullable|uuid',
                'employeeId' => 'required|uuid',
                'reason' => 'required|string|min:1|max:2000',
                'requestKey' => 'required|uuid',
            ]);
            $companyIds = $this->tenantCompanyIdsFor($request->user());

            $result = DB::transaction(function () use ($request, $id, $data, $companyIds) {
                $assetQuery = Asset::query()->whereIn('company_id', $companyIds)->lockForUpdate();
                $branchIds = $this->assignedBranchIds();
                if ($branchIds !== null) $assetQuery->whereIn('branch_id', $branchIds ?: ['__none__']);
                $asset = $assetQuery->findOrFail($id);
                if (! in_array($asset->status, ['confirmed', 'active', 'maintenance'], true)) {
                    throw new AsabException('ASSET_NOT_TRANSFERABLE', 'Only confirmed, active or maintenance assets may change custody.', 'لا يمكن نقل عهدة أصل قيد التسجيل أو متقاعد.', 422);
                }

                $prior = AssetCustodyTransfer::query()->where('company_id', $asset->company_id)
                    ->where('request_key', $data['requestKey'])->first();
                if ($prior) {
                    if ((string) $prior->asset_id !== (string) $asset->id
                        || (string) $prior->from_employee_id !== (string) ($data['fromEmployeeId'] ?? '')
                        || (string) $prior->to_employee_id !== (string) $data['employeeId']
                        || $prior->reason !== trim($data['reason'])) {
                        throw new AsabException('IDEMPOTENCY_CONFLICT', 'The request key was already used for a different transfer.', 'مفتاح الطلب مستخدم لنقل مختلف.', 409);
                    }
                    return $prior;
                }

                $branch = Branch::query()->whereKey($asset->branch_id)
                    ->whereIn('asab_company_id', $companyIds)->firstOrFail();
                $employee = Employee::query()->whereKey($data['employeeId'])
                    ->where('company_id', $asset->company_id)
                    ->where('branch_id', $asset->branch_id)
                    ->where('status', 'active')->first();
                if (! $employee) {
                    throw new AsabException('EMPLOYEE_OUT_OF_SCOPE', 'The selected employee is not active in this asset branch.', 'الموظف المحدد غير نشط أو لا يتبع فرع الأصل.', 422);
                }
                if ((string) $asset->custodian_employee_id === (string) $employee->id) {
                    throw new AsabException('CUSTODY_UNCHANGED', 'The selected employee is already the asset custodian.', 'الموظف المحدد هو أمين العهدة الحالي بالفعل.', 422);
                }
                if ((string) $asset->custodian_employee_id !== (string) ($data['fromEmployeeId'] ?? '')) {
                    throw new AsabException('CUSTODY_CHANGED', 'The asset custodian changed. Refresh the asset before retrying.', 'تغيرت عهدة الأصل؛ حدّث البيانات ثم أعد المحاولة.', 409);
                }
                if ($branchIds !== null && ! in_array((string) $branch->id, $branchIds, true)) {
                    throw new AsabException('BRANCH_OUT_OF_SCOPE', 'The asset branch is outside the accountant scope.', 'فرع الأصل خارج نطاق المحاسب.', 403);
                }

                $actor = $request->user();
                $fromId = $asset->custodian_employee_id;
                $fromName = $asset->custodian;
                $timestamp = now();
                $transfer = AssetCustodyTransfer::create([
                    'company_id' => $asset->company_id,
                    'asset_id' => $asset->id,
                    'from_employee_id' => $fromId,
                    'to_employee_id' => $employee->id,
                    'from_branch_id' => $asset->branch_id,
                    'to_branch_id' => $asset->branch_id,
                    'from_name' => $fromName,
                    'to_name' => $employee->name,
                    'reason' => trim($data['reason']),
                    'actor_id' => $actor->id,
                    'actor_type' => 'asab_user',
                    'actor_name' => $actor->name,
                    'request_key' => $data['requestKey'],
                    'transferred_at' => $timestamp,
                ]);
                $asset->custodian_employee_id = $employee->id;
                $asset->custodian = $employee->name;
                $asset->save();
                app(TimelineService::class)->log(
                    $asset,
                    TimelineEventType::TRANSFERRED,
                    'Custody transferred: '.($fromName ?? '—').' → '.$employee->name.'; reason: '.trim($data['reason']),
                    $actor,
                );

                return $transfer;
            }, 3);

            return $this->ok($this->present($result), 201);
        });
    }

    private function present(AssetCustodyTransfer $transfer): array
    {
        return [
            'id' => $transfer->id,
            'fromEmployeeId' => $transfer->from_employee_id,
            'toEmployeeId' => $transfer->to_employee_id,
            'fromBranchId' => $transfer->from_branch_id,
            'toBranchId' => $transfer->to_branch_id,
            'from' => $transfer->from_name,
            'to' => $transfer->to_name,
            'reason' => $transfer->reason,
            'actorId' => $transfer->actor_id,
            'actorName' => $transfer->actor_name,
            'transferredAt' => $transfer->transferred_at->toIso8601String(),
        ];
    }
}
