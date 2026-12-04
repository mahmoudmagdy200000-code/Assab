<?php

namespace Modules\Admin\Services;

use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabIdentityMap;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\CompanyUser;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\BrandOwner\Models\BrandManager;
use Modules\BrandOwner\Models\BrandOwner;
use Modules\Cashier\Models\Cashier;
use Modules\Supplier\Models\Supplier;

/**
 * Request-time and login-time guard for mobile actors that are linked to a
 * dashboard user or company. Ensures revoked memberships, deactivated
 * dashboard users, and suspended/deleted companies stop mobile access
 * immediately without mutating financial or handover records.
 */
class MobileIdentityStatusGuard
{
    public function isAccessAllowed(mixed $actor): bool
    {
        if ($actor instanceof Cashier) {
            return $this->isBranchOperational($actor->branch_id)
                && $this->isBranchCompanyActive($actor->branch_id);
        }

        if ($actor instanceof BranchManager) {
            if (! $this->isBranchOperational($actor->branch_id) || ! $this->isBranchCompanyActive($actor->branch_id)) {
                return false;
            }

            return $this->isLinkedDashboardActive(
                AsabIdentityMap::ENTITY_BRANCH_MANAGER,
                (string) $actor->getKey(),
                $this->branchCompanyId($actor->branch_id),
            );
        }

        // BrandManager extends BrandOwner: check BrandManager first.
        if ($actor instanceof BrandManager) {
            return $this->isLinkedDashboardActive(
                AsabIdentityMap::ENTITY_BRAND_MANAGER,
                (string) $actor->getKey(),
            );
        }

        if ($actor instanceof BrandOwner) {
            return $this->isLinkedDashboardActive(
                AsabIdentityMap::ENTITY_BRAND_OWNER,
                (string) $actor->getKey(),
            );
        }

        if ($actor instanceof Supplier) {
            return $this->isLinkedDashboardActive(
                AsabIdentityMap::ENTITY_SUPPLIER_USER,
                (string) $actor->getKey(),
            );
        }

        return true;
    }

    private function isLinkedDashboardActive(string $entityType, string $legacyId, ?string $fallbackCompanyId = null): bool
    {
        $map = AsabIdentityMap::where('entity_type', $entityType)
            ->where('legacy_id', $legacyId)
            ->first();

        if ($map === null) {
            return true;
        }

        if ($map->dashboard_type !== 'asab_user' || ! $map->dashboard_id) {
            return false;
        }

        $user = AsabUser::withoutGlobalScope('tenant')->find($map->dashboard_id);
        if (! $user || $user->status !== 'active') {
            return false;
        }

        $companyId = $map->company_id ?? $fallbackCompanyId ?? $user->company_id;
        if ($companyId === null) {
            return true;
        }

        $company = AsabCompany::where('id', $companyId)->first();
        if (! $company || $company->status === 'suspended') {
            return false;
        }

        $membership = CompanyUser::where('company_id', $companyId)
            ->where('user_id', $user->id)
            ->first();

        return $membership === null || $membership->status === 'active';
    }

    private function isBranchOperational(?string $branchId): bool
    {
        if (! $branchId) {
            return true;
        }

        $branch = Branch::whereKey($branchId)->first(['asab_review_status', 'status', 'is_active']);
        if (! $branch) {
            return false;
        }

        if ($branch->asab_review_status !== null && $branch->asab_review_status !== 'approved') {
            return false;
        }

        if ($branch->status !== null && $branch->status !== 'active') {
            return false;
        }

        if ($branch->is_active !== null && ! (bool) $branch->is_active) {
            return false;
        }

        return true;
    }

    private function isBranchCompanyActive(?string $branchId): bool
    {
        $companyId = $this->branchCompanyId($branchId);
        if ($companyId === null) {
            return true;
        }

        $company = AsabCompany::where('id', $companyId)->first();

        return $company !== null && $company->status !== 'suspended';
    }

    private function branchCompanyId(?string $branchId): ?string
    {
        if (! $branchId) {
            return null;
        }

        $companyId = Branch::whereKey($branchId)->value('asab_company_id');

        return $companyId ? (string) $companyId : null;
    }
}
