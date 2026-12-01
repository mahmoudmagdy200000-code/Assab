<?php

namespace Modules\FixedAssets\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\Cashier\Models\Cashier;
use Modules\FixedAssets\Enums\AssetStatus;
use Modules\FixedAssets\Models\AssetType;
use Modules\FixedAssets\Models\AssetZone;
use Modules\FixedAssets\Models\FixedAsset;

class ReferenceDataService
{
    public function zoneInventory(string $branchId): array
    {
        $counts = FixedAsset::query()->where('branch_id', $branchId)
            ->select('zone_id', 'status', DB::raw('COUNT(*) as asset_count'))
            ->groupBy('zone_id', 'status')->get();
        $countsByZone = $counts->groupBy('zone_id');
        $countsByStatus = $counts->groupBy(fn (FixedAsset $asset) => $asset->status->value);

        $zones = AssetZone::query()
            ->where('branch_id', $branchId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->each(fn (AssetZone $zone) => $zone->setAttribute(
                'asset_count',
                (int) ($countsByZone->get($zone->id)?->sum('asset_count') ?? 0),
            ));

        return [
            'zones' => $zones,
            'assetCounts' => [
                'recorded' => (int) $counts->sum('asset_count'),
                'excellent' => (int) ($countsByStatus->get(AssetStatus::EXCELLENT->value)?->sum('asset_count') ?? 0),
                'maintenance' => (int) ($countsByStatus->get(AssetStatus::NEED_ATTENTION->value)?->sum('asset_count') ?? 0),
                'problem' => (int) ($countsByStatus->get(AssetStatus::PROBLEM->value)?->sum('asset_count') ?? 0),
            ],
        ];
    }

    public function types(): Collection
    {
        return AssetType::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    public function employees(string $branchId): Collection
    {
        $managers = BranchManager::query()
            ->where('branch_id', $branchId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'image'])
            ->map(fn ($m) => [
                'id' => $m->id,
                'name' => $m->name,
                'image' => $m->image ? asset('storage/'.$m->image) : '',
            ]);

        $cashiers = Cashier::query()
            ->where('branch_id', $branchId)
            ->orderBy('name')
            ->get(['id', 'name', 'image'])
            ->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'image' => $c->image ? asset('storage/'.$c->image) : '',
            ]);

        return $managers->concat($cashiers)->values();
    }

    public function branches(string $excludeBranchId): Collection
    {
        $sourceBranch = Branch::query()->find($excludeBranchId, ['id', 'asab_company_id', 'asab_brand_id']);

        if (! $sourceBranch || ! $sourceBranch->asab_company_id || ! $sourceBranch->asab_brand_id) {
            return collect();
        }

        return Branch::query()
            ->where('id', '!=', $excludeBranchId)
            ->where('asab_company_id', $sourceBranch->asab_company_id)
            ->where('asab_brand_id', $sourceBranch->asab_brand_id)
            ->orderBy('name')
            ->get(['id', 'name', 'image'])
            ->map(fn ($b) => [
                'id' => $b->id,
                'name' => $b->name,
                'image' => $b->image ? asset('storage/'.$b->image) : '',
            ]);
    }

    public function assets(string $branchId, ?string $search = null): Collection
    {
        $query = FixedAsset::query()
            ->with(['zone', 'assetType', 'assignedTo'])
            ->where('branch_id', $branchId);

        if ($search) {
            $query->where('name', 'like', '%'.$search.'%');
        }

        return $query->orderBy('name')->get();
    }
}
