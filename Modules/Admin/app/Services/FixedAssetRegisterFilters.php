<?php

namespace Modules\Admin\Services;

use Illuminate\Database\Eloquent\Builder;
use Modules\Admin\Support\AssetEnums;
use Modules\Branch\Models\Branch;

/** The shared filter contract for register pages and full-register exports. */
final class FixedAssetRegisterFilters
{
    public function apply(Builder $query, array $filters): Builder
    {
        if (($status = $filters['status'] ?? null) && $status !== 'all') {
            $query->where('status', $status);
        }
        if (($category = $filters['category'] ?? null) && $category !== 'all') {
            $values = AssetEnums::categoryQueryValues((string) $category);
            $query->whereIn('category', $values ?: ['__none__']);
        }
        if (($brandId = $filters['brandId'] ?? null) && $brandId !== 'all') {
            $branchIds = Branch::query()->where('asab_brand_id', $brandId)->pluck('id')->all();
            $query->whereIn('branch_id', $branchIds ?: ['__none__']);
        }
        if (($branchId = $filters['branchId'] ?? null) && $branchId !== 'all') {
            $query->where('branch_id', $branchId);
        }
        if ($year = $filters['year'] ?? null) {
            $year = (int) $year;
            $query->where(fn ($q) => $q->whereYear('purchased_at', $year)
                ->orWhere(fn ($q) => $q->whereNull('purchased_at')->whereYear('created_at', $year)));
        }
        if ($search = $filters['search'] ?? null) {
            $query->where(fn ($q) => $q->where('name', 'like', "%{$search}%")
                ->orWhere('public_id', 'like', "%{$search}%")
                ->orWhere('custodian', 'like', "%{$search}%"));
        }

        return $query;
    }
}
