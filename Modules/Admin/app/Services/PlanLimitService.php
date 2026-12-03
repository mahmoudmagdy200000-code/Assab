<?php

namespace Modules\Admin\Services;

use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabRestaurant;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\CompanySubscription;
use Modules\Admin\Models\Plan;
use Modules\Admin\Models\SubscriptionQuotaUsage;

/**
 * Plan-limit enforcement (COMPANY_DASHBOARD_API_SPEC.md §1.4). Computes live
 * usage and blocks writes that would exceed the company's plan caps with
 * 409 QUOTA_EXCEEDED. null cap = unlimited.
 */
class PlanLimitService
{
    public function __construct(
        private readonly RealtimeBroadcaster $rt,
        private readonly SubscriptionSourceResolver $resolver,
    ) {}

    public function planFor(string $companyId): ?Plan
    {
        return $this->resolver->resolvePlanOrFailClosed($companyId);
    }

    /** @return array<string, int> live usage counts */
    public function usage(string $companyId): array
    {
        $branches = \Modules\Branch\Models\Branch::where('asab_company_id', $companyId)->count();

        return [
            'branches' => $branches,
            'users' => AsabUser::withoutGlobalScopes()->where('company_id', $companyId)->count(),
            'brands' => AsabBrand::withoutGlobalScopes()->where('company_id', $companyId)->count(),
            'restaurants' => AsabRestaurant::withoutGlobalScopes()->where('company_id', $companyId)->count(),
        ];
    }

    /**
     * Quota descriptor per resource: { used, max } (max null = unlimited).
     *
     * @return array<string, array{used:int, max:?int}>
     */
    public function quotas(string $companyId): array
    {
        $plan = $this->planFor($companyId);
        $use = $this->usage($companyId);
        $storage = $this->storage($companyId, $plan);

        return [
            'brands' => ['used' => $use['brands'], 'max' => $plan?->max_brands],
            'restaurants' => ['used' => $use['restaurants'], 'max' => $plan?->max_restaurants],
            'branches' => ['used' => $use['branches'], 'max' => $plan?->max_branches],
            'users' => ['used' => $use['users'], 'max' => $plan?->max_users],
            // Storage is metered in GB (max null = unlimited).
            'storage' => ['used' => $storage['usedGb'], 'max' => $storage['maxGb']],
        ];
    }

    /**
     * Storage usage for a company, summed from its namespaced attachment bytes
     * (uploads are stored under "{companyId}/…"). Cap comes from plans.storage_gb.
     *
     * @return array{usedBytes:int, usedGb:float, maxGb:?int}
     */
    public function storage(string $companyId, ?Plan $plan = null): array
    {
        $bytes = (int) \Modules\Admin\Models\Attachment::where('storage_key', 'like', $companyId.'/%')->sum('size');
        $plan ??= $this->planFor($companyId);

        return [
            'usedBytes' => $bytes,
            'usedGb' => round($bytes / (1024 ** 3), 2),
            'maxGb' => $plan?->storage_gb,
        ];
    }

    /** Throw QUOTA_EXCEEDED if adding one more of $resource would breach the cap. */
    public function assertCanAdd(string $companyId, string $resource): void
    {
        if ($this->planFor($companyId) === null) {
            throw new AsabException('NO_SUBSCRIPTION', 'No subscription for company', 'لا يوجد اشتراك للشركة', 404);
        }

        $quotas = $this->quotas($companyId);
        if (! array_key_exists($resource, $quotas)) {
            throw new \InvalidArgumentException('Unknown quota resource: '.$resource);
        }
        $q = $quotas[$resource];
        if ($q['max'] === null) {
            return;
        }
        if ($q['used'] >= $q['max']) {
            $this->rt->quotaExceeded($companyId, $resource, $q['used'], $q['max']);

            throw new AsabException(
                'QUOTA_EXCEEDED',
                "Plan limit reached for {$resource}",
                'تم بلوغ الحد الأقصى للخطة الحالية',
                409,
                ['resource' => $resource, 'used' => $q['used'], 'max' => $q['max']],
            );
        }
        // Approaching the cap (this add would put usage at >=80%): warn the admins.
        if (($q['used'] + 1) / $q['max'] >= 0.8) {
            $this->rt->quotaWarning($companyId, $resource, $q['used'] + 1, $q['max']);
        }
    }

    /**
     * Serialize quota-consuming writes for a company. Call only inside the
     * transaction that performs the corresponding write so usage and mutation
     * are checked against the same company-level lock on MySQL.
     */
    public function lockCompanyForQuota(string $companyId): void
    {
        AsabCompany::withoutGlobalScopes()
            ->whereKey($companyId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * If downgrading to $targetPlan would leave usage above its caps, list the
     * offending resources (422 QUOTA_WOULD_EXCEED).
     *
     * @return array<int, array{resource:string, used:int, max:int}>
     */
    public function downgradeViolations(string $companyId, Plan $targetPlan): array
    {
        $use = $this->usage($companyId);
        $caps = ['branches' => $targetPlan->max_branches, 'users' => $targetPlan->max_users,
            'brands' => $targetPlan->max_brands, 'restaurants' => $targetPlan->max_restaurants];
        $violations = [];
        foreach ($caps as $res => $max) {
            if ($max !== null && ($use[$res] ?? 0) > $max) {
                $violations[] = ['resource' => $res, 'used' => $use[$res], 'max' => $max];
            }
        }

        return $violations;
    }

    /** Refresh the cached usage snapshot row. */
    public function refreshSnapshot(string $companyId): void
    {
        $use = $this->usage($companyId);
        SubscriptionQuotaUsage::updateOrCreate(['company_id' => $companyId], [
            'used_branches' => $use['branches'], 'used_users' => $use['users'],
            'used_brands' => $use['brands'], 'used_restaurants' => $use['restaurants'],
            'computed_at' => now(),
        ]);
    }
}
