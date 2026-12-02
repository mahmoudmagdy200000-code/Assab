<?php

namespace Modules\Admin\Services;

use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Models\AsabSubscription;
use Modules\Admin\Models\CompanyModule;
use Modules\Admin\Models\CompanySubscription;
use Modules\Admin\Models\Plan;

/**
 * Shared read/sync resolver for DEC-02:
 * - CompanySubscription is canonical for company-level subscriptions.
 * - Read-only fallback to a single non-deleted company-level AsabSubscription
 *   when no CompanySubscription exists, failing closed on unresolved/ambiguous rows.
 * - Atomic write-through sync for targeted fields on non-conflicting company-level
 *   System Admin mutations only; brand/restaurant scopes stay strictly isolated.
 */
class SubscriptionSourceResolver
{
    public function resolveForCompany(string $companyId): CompanySubscription
    {
        $sub = CompanySubscription::withoutGlobalScopes()
            ->with('plan')
            ->where('company_id', $companyId)
            ->first();

        if ($sub !== null) {
            if ($sub->plan === null) {
                throw new AsabException(
                    'SUBSCRIPTION_PLAN_INVALID',
                    'The company subscription references a missing plan.',
                    'الخطة المرتبطة بالاشتراك غير صالحة',
                    409,
                );
            }

            return $sub;
        }

        $legacyRows = AsabSubscription::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('company_id', $companyId)
            ->whereNull('brand_id')
            ->whereNull('restaurant_id')
            ->limit(2)
            ->get();

        if ($legacyRows->count() === 0) {
            throw new AsabException('NO_SUBSCRIPTION', 'No subscription for company', 'لا يوجد اشتراك للشركة', 404);
        }
        if ($legacyRows->count() !== 1) {
            throw new AsabException(
                'SUBSCRIPTION_SOURCE_AMBIGUOUS',
                'Multiple legacy company subscriptions require reconciliation.',
                'توجد سجلات اشتراك متعارضة للشركة وتحتاج إلى مطابقة',
                409,
            );
        }

        $legacy = $legacyRows->first();
        $plan = $this->resolveExactPlanForLabel((string) $legacy->plan);
        if ($plan === null) {
            throw new AsabException(
                'LEGACY_PLAN_UNRESOLVED',
                'Legacy subscription plan is unresolved.',
                'خطة الاشتراك القديمة غير معروفة',
                409,
            );
        }

        $projection = new CompanySubscription([
            'company_id' => $companyId,
            'plan_id' => $plan->id,
            'status' => $legacy->status ?? 'active',
            'billing_cycle' => 'monthly',
            'current_period_start' => $legacy->created_at,
            'current_period_end' => $legacy->expires_at,
            'start_date' => $legacy->created_at,
            'days_remaining' => $legacy->days_left,
            'auto_renew' => (bool) $legacy->auto_renew,
        ]);
        $projection->setAttribute('id', $legacy->id);
        $projection->setRelation('plan', $plan);

        return $projection;
    }

    /**
     * Resolve active plan for quota checks: returns null ONLY when no
     * subscription exists (NO_SUBSCRIPTION); fails closed on unresolved,
     * ambiguous, or invalid subscription sources.
     */
    public function resolvePlanOrFailClosed(string $companyId): ?Plan
    {
        try {
            return $this->resolveForCompany($companyId)->plan;
        } catch (AsabException $e) {
            if ($e->errorCode === 'NO_SUBSCRIPTION') {
                return null;
            }
            throw $e;
        }
    }

    /** Exact 1:1 catalog match by code, name_ar, or name_en; never guesses. */
    public function resolveExactPlanForLabel(string $planLabel): ?Plan
    {
        $label = trim($planLabel);
        if ($label === '') {
            return null;
        }

        $plans = Plan::query()->where(function ($query) use ($label) {
            $query->whereRaw('LOWER(code) = ?', [mb_strtolower($label)])
                ->orWhere('name_ar', $label)
                ->orWhere('name_en', $label);
        })->limit(2)->get();

        return $plans->count() === 1 ? $plans->first() : null;
    }

    /**
     * Sync ONLY the targeted fields of a company-level AsabSubscription mutation
     * into an existing non-conflicting CompanySubscription inside the caller's
     * DB transaction. Never silently overwrites historical conflicts, never
     * touches non-targeted fields, and never fabricates a new CompanySubscription.
     *
     * @param  'plan'|'renew'|'status'  $operation
     */
    public function syncCompanySubscriptionFromLegacy(
        AsabSubscription $legacy,
        string $operation,
        ?Plan $explicitPlan = null,
        ?string $previousLegacyPlanLabel = null,
    ): ?CompanySubscription {
        if ($legacy->brand_id !== null || $legacy->restaurant_id !== null || ! $legacy->company_id) {
            return null;
        }

        $canonical = CompanySubscription::withoutGlobalScopes()
            ->with('plan')
            ->where('company_id', $legacy->company_id)
            ->lockForUpdate()
            ->first();

        // Never fabricate unknown contractual values for legacy-only companies.
        if ($canonical === null) {
            return null;
        }

        // Refuse silent overwrite if canonical and legacy were already historically drifted.
        if ($operation === 'plan' && $previousLegacyPlanLabel !== null) {
            $prevPlan = $this->resolveExactPlanForLabel($previousLegacyPlanLabel);
            if ($prevPlan === null || $prevPlan->id !== $canonical->plan_id) {
                throw new AsabException(
                    'SUBSCRIPTION_SOURCE_CONFLICT',
                    'Existing company subscription conflicts with legacy record; manual reconciliation required.',
                    'يوجد تعارض تاريخي بين سجل الاشتراك المرجعي والقديم ويتطلب مطابقة يدوية',
                    409,
                );
            }
        } elseif ($operation !== 'plan') {
            $currentLegacyPlan = $this->resolveExactPlanForLabel((string) $legacy->plan);
            if ($currentLegacyPlan === null || $currentLegacyPlan->id !== $canonical->plan_id) {
                throw new AsabException(
                    'SUBSCRIPTION_SOURCE_CONFLICT',
                    'Existing company subscription conflicts with legacy record; manual reconciliation required.',
                    'يوجد تعارض تاريخي بين سجل الاشتراك المرجعي والقديم ويتطلب مطابقة يدوية',
                    409,
                );
            }
        }

        if ($operation === 'plan') {
            if ($explicitPlan === null) {
                return null;
            }
            $canonical->update(['plan_id' => $explicitPlan->id]);
            $this->regateModules($legacy->company_id, $explicitPlan);
        } elseif ($operation === 'renew') {
            $canonical->update([
                'status' => 'active',
                'current_period_end' => $legacy->expires_at ?? $canonical->current_period_end,
                'days_remaining' => $legacy->days_left,
            ]);
        } elseif ($operation === 'status') {
            $mappedStatus = match ($legacy->status) {
                'expired', 'cancelled', 'suspended' => $legacy->status,
                default => 'active',
            };
            $canonical->update(['status' => $mappedStatus]);
        }

        return $canonical->fresh('plan');
    }

    public function regateModules(string $companyId, Plan $plan): void
    {
        $included = $plan->modules_included ?? [];
        CompanyModule::withoutGlobalScopes()->where('company_id', $companyId)->get()->each(function (CompanyModule $m) use ($included) {
            $inPlan = in_array($m->module_key, $included, true);
            $m->update(['is_in_plan' => $inPlan, 'is_active' => $inPlan ? $m->is_active : false]);
        });
    }
}
