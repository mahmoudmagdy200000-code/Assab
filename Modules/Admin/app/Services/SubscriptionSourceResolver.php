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
 * - Read-only fallback to a single company-level AsabSubscription when no
 *   CompanySubscription exists, failing closed on ambiguous legacy rows.
 * - Atomic write-through sync for company-level System Admin mutations only,
 *   keeping brand/restaurant-scoped subscriptions strictly isolated.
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
            ->where('company_id', $companyId)
            ->whereNull('brand_id')
            ->whereNull('restaurant_id')
            ->limit(2)
            ->get();

        if ($legacyRows->count() === 0) {
            throw new AsabException('NOT_FOUND', 'No subscription for company', 'لا يوجد اشتراك للشركة', 404);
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
            throw new AsabException('NOT_FOUND', 'Legacy subscription plan is unresolved', 'خطة الاشتراك القديمة غير معروفة', 404);
        }

        $projection = new CompanySubscription([
            'company_id' => $companyId,
            'plan_id' => $plan->id,
            'status' => $legacy->status ?? 'active',
            'billing_cycle' => 'monthly',
            'current_period_start' => $legacy->created_at ?? now(),
            'current_period_end' => $legacy->expires_at ?? now()->addMonth(),
            'start_date' => $legacy->created_at ?? now(),
            'days_remaining' => $legacy->days_left,
            'auto_renew' => (bool) $legacy->auto_renew,
        ]);
        $projection->setAttribute('id', $legacy->id);
        $projection->setRelation('plan', $plan);

        return $projection;
    }

    /**
     * Resolve active plan for quota checks: returns null only when no
     * subscription exists; fails closed on ambiguous or invalid sources.
     */
    public function resolvePlanOrFailClosed(string $companyId): ?Plan
    {
        try {
            return $this->resolveForCompany($companyId)->plan;
        } catch (AsabException $e) {
            if ($e->errorCode === 'NOT_FOUND') {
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
     * Sync a company-level AsabSubscription mutation into CompanySubscription
     * inside the caller's DB transaction. Brand/restaurant rows are ignored.
     */
    public function syncCompanySubscriptionFromLegacy(AsabSubscription $legacy, ?Plan $explicitPlan = null): ?CompanySubscription
    {
        if ($legacy->brand_id !== null || $legacy->restaurant_id !== null || ! $legacy->company_id) {
            return null;
        }

        $canonical = CompanySubscription::withoutGlobalScopes()
            ->where('company_id', $legacy->company_id)
            ->lockForUpdate()
            ->first();

        $mappedStatus = match ($legacy->status) {
            'expired', 'cancelled', 'suspended' => $legacy->status,
            default => 'active',
        };

        if ($canonical !== null) {
            $updates = [
                'status' => $mappedStatus,
                'current_period_end' => $legacy->expires_at ?? $canonical->current_period_end,
                'days_remaining' => $legacy->days_left,
            ];
            if ($explicitPlan !== null) {
                $updates['plan_id'] = $explicitPlan->id;
            }
            $canonical->update($updates);
            if ($explicitPlan !== null) {
                $this->regateModules($legacy->company_id, $explicitPlan);
            }

            return $canonical->fresh('plan');
        }

        // Only promote if there is no ambiguous multiple-legacy conflict.
        $legacyCount = AsabSubscription::withoutGlobalScopes()
            ->where('company_id', $legacy->company_id)
            ->whereNull('brand_id')
            ->whereNull('restaurant_id')
            ->count();
        if ($legacyCount > 1) {
            return null;
        }

        $plan = $explicitPlan ?? $this->resolveExactPlanForLabel((string) $legacy->plan);
        if ($plan === null) {
            return null;
        }

        $created = CompanySubscription::create([
            'company_id' => $legacy->company_id,
            'plan_id' => $plan->id,
            'status' => $mappedStatus,
            'billing_cycle' => 'monthly',
            'current_period_start' => $legacy->created_at ?? now(),
            'current_period_end' => $legacy->expires_at ?? now()->addMonth(),
            'start_date' => $legacy->created_at ?? now(),
            'days_remaining' => $legacy->days_left,
            'auto_renew' => (bool) ($legacy->auto_renew ?? true),
        ]);
        $this->regateModules($legacy->company_id, $plan);

        return $created->fresh('plan');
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
