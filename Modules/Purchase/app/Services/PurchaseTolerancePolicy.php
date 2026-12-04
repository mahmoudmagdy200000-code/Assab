<?php

namespace Modules\Purchase\Services;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabIdentityMap;
use Modules\Admin\Models\AsabRestaurant;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Setting;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\BrandOwner\Models\BrandManager;
use Modules\BrandOwner\Models\BrandOwner;
use Modules\Purchase\Models\PurchaseOrderItem;

class PurchaseTolerancePolicy
{
    private const SETTINGS_KEY = 'purchase_tolerance';

    public function settings(string $companyId, bool $lock = false): array
    {
        $settings = Setting::where('company_id', $companyId)
            ->where('group_key', self::SETTINGS_KEY)
            ->when($lock, fn ($query) => $query->sharedLock())->first();

        return $settings?->payload ?? [
            'percentageBasisPoints' => 500,
            'capHalalas' => 10000,
            'revision' => 0,
        ];
    }

    public function update(AsabUser $actor, array $settings): void
    {
        $companyId = $actor->company_id;
        if (! $companyId || ! $actor->hasAnyAsabRole(['company-admin'])
            || ! $this->hasActiveMembership($actor, $companyId)) {
            throw new AsabException('TOLERANCE_SETTINGS_FORBIDDEN', 'Only your company administrator may change purchase tolerance.', status: 403);
        }

        DB::transaction(function () use ($companyId, $actor, $settings) {
            AsabCompany::withoutGlobalScopes()->whereKey($companyId)->lockForUpdate()->firstOrFail();
            $previous = $this->settings($companyId);
            if ($previous['percentageBasisPoints'] === (int) $settings['percentageBasisPoints']
                && $previous['capHalalas'] === (int) $settings['capHalalas']) {
                return;
            }
            Setting::updateOrCreate(['company_id' => $companyId, 'group_key' => self::SETTINGS_KEY], [
                'payload' => [
                    'percentageBasisPoints' => (int) $settings['percentageBasisPoints'],
                    'capHalalas' => (int) $settings['capHalalas'],
                    'revision' => $previous['revision'] + 1,
                    'updatedById' => $actor->id,
                    'updatedAt' => now()->toISOString(),
                ],
            ]);
        });
    }

    public function approvedLineValue(PurchaseOrderItem $line): BigDecimal
    {
        return BigDecimal::max(0, BigDecimal::of($line->unit_price)
            ->multipliedBy($line->quantity_confirmed ?? $line->quantity_ordered)
            ->minus($line->discount ?? 0));
    }

    public function compare(array $settings, BigDecimal $lineValue, BigDecimal $variance): array
    {
        $percentageLimit = $lineValue->multipliedBy($settings['percentageBasisPoints'])->withPointMovedLeft(4);
        $limit = BigDecimal::min($percentageLimit, BigDecimal::of($settings['capHalalas'])->withPointMovedLeft(2));
        $varianceHalalas = $variance->withPointMovedRight(2)->toScale(0, RoundingMode::HALF_UP)->toInt();
        // Compare the payable halalas to the exact cap. Rounding the cap up could widen authority.
        $limitHalalas = $limit->withPointMovedRight(2)->toScale(0, RoundingMode::DOWN)->toInt();

        return [
            'line_value_halalas' => $lineValue->withPointMovedRight(2)->toScale(0, RoundingMode::HALF_UP)->toInt(),
            'variance_halalas' => $varianceHalalas,
            'limit_halalas' => $limitHalalas,
            'settings_revision' => $settings['revision'],
            'percentage_basis_points' => $settings['percentageBasisPoints'],
            'cap_halalas' => $settings['capHalalas'],
            'required_roles' => $varianceHalalas <= $limitHalalas ? ['branch-manager'] : ['brand-owner', 'brand-manager'],
        ];
    }

    /** Resolve an active, scoped decision-maker and the identity used in existing audits. */
    public function actor(mixed $user, Branch $branch): array
    {
        $authorization = app(PurchaseAuthorizationService::class);
        $legacyRole = match (true) {
            $user instanceof BranchManager
                && in_array((string) $branch->id, $authorization->resolveActingBranchIds($user), true) => 'branch-manager',
            $user instanceof BrandManager
                && $authorization->ensureActiveBrandOwner($user) !== null => 'brand-manager',
            $user instanceof BrandOwner && ! $user instanceof BrandManager
                && $authorization->ensureActiveBrandOwner($user) !== null => 'brand-owner',
            default => null,
        };

        $companyId = (string) $branch->asab_company_id;
        if ($legacyRole !== null) {
            $entity = match ($legacyRole) {
                'branch-manager' => AsabIdentityMap::ENTITY_BRANCH_MANAGER,
                'brand-manager' => AsabIdentityMap::ENTITY_BRAND_MANAGER,
                'brand-owner' => AsabIdentityMap::ENTITY_BRAND_OWNER,
            };
            $identity = AsabIdentityMap::where('entity_type', $entity)
                ->where('legacy_id', $user->id)->where('dashboard_type', 'asab_user')
                ->where(fn ($query) => $query->whereNull('company_id')->orWhere('company_id', $companyId))
                ->first();
            $user = $identity ? AsabUser::withoutGlobalScopes()->find($identity->dashboard_id) : null;
        }

        if (! $user instanceof AsabUser || ! $this->hasActiveMembership($user, $companyId)) {
            throw $this->forbidden();
        }

        $roles = [];
        if (in_array((string) $branch->id, $authorization->resolveActingBranchIds($user), true)) {
            $roles[] = 'branch-manager';
        }

        $brandId = $branch->asab_brand_id ?? AsabRestaurant::withoutGlobalScopes()
            ->whereKey($branch->asab_restaurant_id)->where('company_id', $companyId)->value('brand_id');
        if ($brandId && AsabBrand::withoutGlobalScopes()->whereKey($brandId)->where('company_id', $companyId)->exists()) {
            foreach ($user->roleAssignments()->whereIn('role_key', ['brand-owner', 'brand-manager'])->get() as $assignment) {
                if ($assignment->scope === 'brand'
                    && in_array($brandId, $assignment->brand_ids ?? [], true)
                    && (empty($assignment->branch_ids) || in_array($branch->id, $assignment->branch_ids, true))) {
                    $roles[] = $assignment->role_key;
                }
            }
        }

        $roles = array_values(array_unique($roles));
        if ($legacyRole !== null) {
            $roles = array_values(array_intersect($roles, [$legacyRole]));
        }
        if ($roles === []) {
            throw $this->forbidden();
        }

        return ['user' => $user, 'roles' => $roles];
    }

    public function assertMayDecide(array $actor, array $comparison): string
    {
        $roles = array_values(array_intersect($comparison['required_roles'], $actor['roles']));
        if ($roles === []) {
            throw $this->forbidden();
        }

        return $roles[0];
    }

    private function hasActiveMembership(AsabUser $user, string $companyId): bool
    {
        return $companyId !== '' && $user->company_id === $companyId && $user->status === 'active'
            && ! $user->must_change_password
            && CompanyUser::where('company_id', $companyId)->where('user_id', $user->id)
                ->where('status', 'active')->exists();
    }

    private function forbidden(): AsabException
    {
        return new AsabException('PURCHASE_VARIANCE_FORBIDDEN', 'This purchase difference requires an authorized manager for the branch and tolerance level.', status: 403);
    }
}
