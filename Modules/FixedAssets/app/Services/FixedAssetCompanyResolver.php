<?php

namespace Modules\FixedAssets\Services;

use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabRestaurant;
use Modules\Branch\Models\Branch;

final class FixedAssetCompanyResolver
{
    public const LEGACY_SCOPE = '00000000-0000-0000-0000-000000000000';

    public static function forBranch(string $branchId): ?string
    {
        $branch = Branch::query()->find($branchId);
        if (! $branch) {
            return null;
        }
        if ($branch->asab_company_id) {
            return (string) $branch->asab_company_id;
        }
        if ($branch->asab_restaurant_id) {
            return AsabRestaurant::withoutGlobalScope('tenant')
                ->whereKey($branch->asab_restaurant_id)
                ->value('company_id');
        }
        if ($branch->asab_brand_id) {
            return AsabBrand::withoutGlobalScope('tenant')
                ->whereKey($branch->asab_brand_id)
                ->value('company_id');
        }

        return null;
    }
}
