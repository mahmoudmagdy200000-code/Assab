<?php

namespace Modules\Admin\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabRestaurant;
use Modules\Branch\Models\Branch;

/**
 * Guards organization hierarchy (Company -> Brand -> Restaurant -> Branch)
 * against destructive deletion and unauthorized cross-company reassignment.
 */
class HierarchyIntegrityService
{
    /**
     * Tables and FK columns that anchor operational or financial history to a branch.
     *
     * @var array<string, list<string>>
     */
    private const BRANCH_HISTORY_TABLES = [
        'shifts' => ['branch_id'],
        'branch_manager_shifts' => ['branch_id'],
        'cashiers' => ['branch_id'],
        'branch_managers' => ['branch_id'],
        'custody_requests' => ['branch_id'],
        'custody_transactions' => ['branch_id'],
        'asab_operations' => ['branch_id'],
        'expenses' => ['branch_id'],
        'purchase_orders' => ['branch_id', 'from_branch_id', 'to_branch_id'],
        'goods_receipts' => ['branch_id'],
        'return_orders' => ['branch_id'],
        'inventory_sessions' => ['branch_id'],
        'waste_damage_reports' => ['branch_id'],
        'fixed_assets' => ['branch_id'],
        'cash_sales_transfer_requests' => ['branch_id'],
        'shift_liability_allocations' => ['branch_id'],
        'company_users' => ['branch_id'],
    ];

    public function assertBrandDeletable(string $brandId): void
    {
        if (AsabRestaurant::where('brand_id', $brandId)->exists()
            || Branch::where('asab_brand_id', $brandId)->exists()) {
            throw new AsabException(
                'BRAND_HAS_DEPENDENTS',
                'Brand has restaurants or branches and cannot be deleted',
                'العلامة تحتوي على مطاعم أو فروع ولا يمكن حذفها',
                409,
            );
        }
    }

    public function assertRestaurantDeletable(string $restaurantId): void
    {
        if (Branch::where('asab_restaurant_id', $restaurantId)->exists()) {
            throw new AsabException(
                'RESTAURANT_HAS_BRANCHES',
                'Restaurant has branches and cannot be deleted',
                'المطعم يحتوي على فروع ولا يمكن حذفه',
                409,
            );
        }
    }

    public function assertBranchDeletable(string $branchId): void
    {
        foreach (self::BRANCH_HISTORY_TABLES as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($columns as $col) {
                if (Schema::hasColumn($table, $col)
                    && DB::table($table)->where($col, $branchId)->exists()) {
                    throw new AsabException(
                        'BRANCH_HAS_HISTORY',
                        'Branch has operational or financial history and cannot be deleted',
                        'لا يمكن حذف فرع يحتوي على سجل تشغيلي أو مالي',
                        409,
                    );
                }
            }
        }
    }

    public function assertBranchRestaurantLinkAllowed(Branch $branch, AsabRestaurant $restaurant): void
    {
        if ($branch->asab_company_id !== null && $branch->asab_company_id !== $restaurant->company_id) {
            throw new AsabException(
                'CROSS_COMPANY_REASSIGNMENT_FORBIDDEN',
                'Branch belongs to another company and cannot be reassigned across companies',
                'الفرع يتبع لشركة أخرى ولا يمكن نقله بين الشركات',
                409,
            );
        }
    }
}
