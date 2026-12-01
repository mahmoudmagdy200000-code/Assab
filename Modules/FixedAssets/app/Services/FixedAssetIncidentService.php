<?php

namespace Modules\FixedAssets\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabIdentityMap;
use Modules\Admin\Models\AsabRestaurant;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\Asset;
use Modules\Admin\Models\Employee;
use Modules\Admin\Services\EmployeeLedgerService;
use Modules\Admin\Services\MobileBranchScopeService;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\BrandOwner\Models\BrandManager;
use Modules\BrandOwner\Models\BrandOwner;
use Modules\FixedAssets\Enums\TimelineEventType;
use Modules\FixedAssets\Models\FixedAsset;
use Modules\FixedAssets\Models\FixedAssetIncident;
use Modules\FixedAssets\Models\ReceiveItem;

class FixedAssetIncidentService
{
    public function __construct(
        private readonly EmployeeLedgerService $ledger,
        private readonly MobileBranchScopeService $scope,
        private readonly TimelineService $timeline,
    ) {}

    public function ownerBranches(BrandOwner $owner): Builder
    {
        if ($owner instanceof BrandManager) {
            return Branch::query()->whereRaw('1 = 0');
        }

        $mapping = AsabIdentityMap::query()
            ->where('entity_type', AsabIdentityMap::ENTITY_BRAND_OWNER)
            ->where('legacy_id', $owner->id)
            ->first();
        $users = AsabUser::withoutGlobalScope('tenant')->where('status', 'active');
        $user = $mapping
            ? $users->whereKey($mapping->dashboard_id)->first()
            : $users->where('email', $owner->email)->first();

        if (! $user?->company_id || ($mapping && (
            $mapping->dashboard_type !== 'asab_user'
            || ($mapping->company_id && $mapping->company_id !== $user->company_id)
        ))) {
            return Branch::query()->whereRaw('1 = 0');
        }

        $brandIds = AsabBrand::withoutGlobalScope('tenant')
            ->where('company_id', $user->company_id)
            ->whereIn('id', $this->scope->visibleBrandIds($owner))
            ->pluck('id');
        $restaurants = AsabRestaurant::withoutGlobalScope('tenant')->where('company_id', $user->company_id)
            ->whereIn('brand_id', $brandIds)->select('id');

        return Branch::query()
            ->where('asab_company_id', $user->company_id)
            ->where(fn (Builder $query) => $query->whereIn('asab_brand_id', $brandIds)
                ->orWhere(fn (Builder $legacy) => $legacy->whereNull('asab_brand_id')
                    ->whereIn('asab_restaurant_id', $restaurants)));
    }

    /**
     * Called from a reporting transaction after the fixed asset row is locked.
     * Both report types can attach to an existing incident in the same branch.
     */
    public function report(
        FixedAsset $asset,
        BranchManager $reporter,
        string $kind,
        string $reason,
        ?string $linkedIncidentId,
        ?string $previousIncidentId = null,
        ?string $handoverSenderId = null,
    ): FixedAssetIncident {
        $branch = Branch::query()->findOrFail($reporter->branch_id);
        abort_unless($asset->branch_id === $branch->id, 404);
        $brandId = $this->branchBrand($branch);
        abort_unless($branch->asab_company_id && $brandId, 422, 'Branch ownership could not be verified.');

        if ($linkedIncidentId !== null) {
            return FixedAssetIncident::query()
                ->where('fixed_asset_id', $asset->id)
                ->where('branch_id', $branch->id)
                ->where('company_id', $branch->asab_company_id)
                ->where('brand_id', $brandId)
                ->where('kind', $kind)
                ->findOrFail($linkedIncidentId);
        }

        $previous = $this->branchAssetIncidents($asset->id, $branch)->lockForUpdate()->value('id');
        abort_unless($previous === $previousIncidentId, 409,
            'The asset incident history changed. Review the existing incidents before creating a new one.');

        [$original, $receipt] = $this->documentedAsset($asset, $branch);
        $employee = $this->responsibleEmployee($original, $asset, $branch, $handoverSenderId);
        $at = now();
        $incident = FixedAssetIncident::create([
            'fixed_asset_id' => $asset->id,
            'branch_id' => $branch->id,
            'company_id' => $branch->asab_company_id,
            'brand_id' => $brandId,
            'employee_id' => $employee?->id,
            'employee_name' => $employee?->name,
            'recorded_asset_id' => $original?->id,
            'receipt_item_id' => $receipt?->id,
            'original_value_halalas' => $original?->documentedOriginalValueHalalas(),
            'book_value_halalas' => $original?->book_value,
            'reported_by_id' => $reporter->id,
            'kind' => $kind,
            'reason' => $reason,
            'reported_at' => $at,
        ]);
        $this->timeline->log($incident, TimelineEventType::SUBMITTED, 'Loss or damage reported', $reporter, $at);

        return $incident;
    }

    public function decide(
        string $incidentId,
        BrandOwner $owner,
        string $decision,
        string $reason,
        ?int $legacyHalalas = null,
    ): FixedAssetIncident {
        return DB::transaction(function () use ($incidentId, $owner, $decision, $reason, $legacyHalalas) {
            $assetId = $this->forOwner($owner)->findOrFail($incidentId)->fixed_asset_id;
            FixedAsset::withTrashed()->lockForUpdate()->findOrFail($assetId);
            $incident = $this->forOwner($owner)->lockForUpdate()->findOrFail($incidentId);
            $branch = $this->ownerBranches($owner)->findOrFail($incident->branch_id);
            abort_unless($incident->company_id === $branch->asab_company_id
                && $incident->brand_id === $this->branchBrand($branch), 404);

            if ($legacyHalalas !== null && $legacyHalalas !== $incident->original_value_halalas) {
                throw new AsabException('FIXED_ASSET_APP_UPDATE_REQUIRED',
                    'Use the documented original value in the updated app.',
                    'استخدم قيمة الجرد الأولي الموثقة في التطبيق المحدّث.', 422);
            }
            if ($incident->decision !== null) {
                if ($incident->decision === $decision && $incident->decision_reason === $reason) {
                    return $incident;
                }
                throw new AsabException('FIXED_ASSET_INCIDENT_ALREADY_DECIDED',
                    'A different decision is already recorded for this incident.',
                    'يوجد قرار مختلف مسجل لهذه الواقعة.', 409);
            }
            if ($decision === 'charge' && ($incident->original_value_halalas <= 0
                || $incident->recorded_asset_id === null || $incident->employee_id === null
                || ! Employee::withoutGlobalScope('tenant')->where('company_id', $incident->company_id)
                    ->whereKey($incident->employee_id)->lockForUpdate()->exists())) {
                throw new AsabException('FIXED_ASSET_INCIDENT_UNVERIFIED',
                    'The documented original value and responsible employee must be verified before posting.',
                    'يجب توثيق قيمة الجرد الأولي والموظف المسؤول قبل الترحيل.', 422);
            }

            $at = now();
            $incident->update([
                'decision' => $decision,
                'decided_by_id' => $owner->id,
                'decision_reason' => $reason,
                'decided_at' => $at,
            ]);
            $type = match ($decision) {
                'charge' => TimelineEventType::REVIEWED,
                'close_without_charge' => TimelineEventType::APPROVED,
                'reject' => TimelineEventType::REJECTED,
            };
            $this->timeline->log($incident, $type, $decision, $owner, $at);
            if ($decision === 'charge') {
                $this->ledger->postFixedAssetDebt($incident);
            }

            return $incident;
        }, 3);
    }

    public function forOwner(BrandOwner $owner): Builder
    {
        $branches = $this->ownerBranches($owner)->select('id');

        return FixedAssetIncident::query()->whereIn('branch_id', $branches)
            ->whereExists(function ($query) {
                $query->selectRaw('1')->from('branches')
                    ->leftJoin('asab_restaurants', 'asab_restaurants.id', '=', 'branches.asab_restaurant_id')
                    ->whereColumn('branches.id', 'fixed_asset_incidents.branch_id')
                    ->whereColumn('branches.asab_company_id', 'fixed_asset_incidents.company_id')
                    ->whereRaw('COALESCE(branches.asab_brand_id, asab_restaurants.brand_id) = fixed_asset_incidents.brand_id');
            });
    }

    public function branchAssetIncidents(string $assetId, Branch $branch): Builder
    {
        return FixedAssetIncident::query()->where('fixed_asset_id', $assetId)->where('branch_id', $branch->id)
            ->where('company_id', $branch->asab_company_id)->where('brand_id', $this->branchBrand($branch))
            ->orderByDesc('created_at')->orderByDesc('id');
    }

    private function branchBrand(Branch $branch): ?string
    {
        $id = $branch->asab_brand_id ?? AsabRestaurant::withoutGlobalScope('tenant')
            ->where('company_id', $branch->asab_company_id)
            ->whereKey($branch->asab_restaurant_id)->value('brand_id');

        return AsabBrand::withoutGlobalScope('tenant')
            ->where('company_id', $branch->asab_company_id)->whereKey($id)->value('id');
    }

    /** @return array{?Asset, ?ReceiveItem} */
    private function documentedAsset(FixedAsset $asset, Branch $branch): array
    {
        $assets = Asset::withoutGlobalScope('tenant')
            ->where('company_id', $branch->asab_company_id)->where('branch_id', $branch->id);
        if ($asset->asab_asset_id !== null) {
            return [$assets->lockForUpdate()->find($asset->asab_asset_id), null];
        }

        $receipts = ReceiveItem::query()->where('fixed_asset_id', $asset->id)
            ->with(['pendingReceipt', 'session'])
            ->whereHas('pendingReceipt', fn (Builder $q) => $q->where('recipient_branch_id', $branch->id)
                ->where('status', 'received')->whereNotNull('received_at')->whereNotNull('asab_asset_id'))
            ->whereHas('session', fn (Builder $q) => $q->where('recipient_branch_id', $branch->id)
                ->whereNotNull('received_at'))
            ->limit(2)->get();
        if ($receipts->count() !== 1) {
            return [null, null];
        }
        $receipt = $receipts->first();
        $original = $assets->lockForUpdate()->find($receipt->pendingReceipt->asab_asset_id);
        if (! $original?->received_at || $original->received_by_id !== $receipt->session->received_by_id
            || ! $original->received_at->equalTo($receipt->pendingReceipt->received_at)
            || ! $original->received_at->equalTo($receipt->session->received_at)) {
            return [null, null];
        }

        return [$original, $receipt];
    }

    private function responsibleEmployee(?Asset $original, FixedAsset $asset, Branch $branch, ?string $handoverSenderId): ?Employee
    {
        $employees = Employee::withoutGlobalScope('tenant')
            ->where('company_id', $branch->asab_company_id)->where('branch_id', $branch->id);
        if ($original?->custodian_employee_id && $handoverSenderId === null) {
            return $employees->find($original->custodian_employee_id);
        }

        $managerId = $handoverSenderId ?? ($asset->assigned_to_type === (new BranchManager)->getMorphClass()
            ? $asset->assigned_to_id : null);
        $userId = AsabIdentityMap::query()
            ->where('entity_type', AsabIdentityMap::ENTITY_BRANCH_MANAGER)
            ->where('legacy_id', $managerId)->where('dashboard_type', 'asab_user')
            ->where('company_id', $branch->asab_company_id)->value('dashboard_id');
        if (! $userId) {
            return null;
        }
        $matches = $employees->where('asab_user_id', $userId)->limit(2)->get();

        if ($matches->count() !== 1) {
            return null;
        }
        $employee = $matches->first();
        if ($original?->custodian_employee_id && $original->custodian_employee_id !== $employee->id) {
            return null;
        }

        return $employee;
    }
}
