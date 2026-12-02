<?php

namespace Modules\Admin\Services;

use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabSubscription;
use Modules\Admin\Models\CompanySubscription;

/**
 * Read-only historical subscription reconciliation report (DEC-02).
 * Never mutates historical records, prices, or catalog entries.
 */
class SubscriptionReconciliationService
{
    public function __construct(private readonly SubscriptionSourceResolver $resolver) {}

    /** @return array<string, mixed> */
    public function report(): array
    {
        $ambiguousLegacy = [];
        $driftedCompanyVsLegacy = [];
        $unmappedLegacyPlans = [];

        $companies = AsabCompany::withoutGlobalScopes()->get(['id', 'name']);
        foreach ($companies as $company) {
            $canonical = CompanySubscription::withoutGlobalScopes()
                ->with('plan')
                ->where('company_id', $company->id)
                ->first();

            $legacyRows = AsabSubscription::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereNull('brand_id')
                ->whereNull('restaurant_id')
                ->get();

            if ($canonical === null && $legacyRows->count() > 1) {
                $ambiguousLegacy[] = [
                    'company_id' => $company->id,
                    'legacy_count' => $legacyRows->count(),
                    'legacy_ids' => $legacyRows->pluck('id')->all(),
                ];
            }

            foreach ($legacyRows as $legacy) {
                $mappedPlan = $this->resolver->resolveExactPlanForLabel((string) $legacy->plan);
                if ($mappedPlan === null) {
                    $unmappedLegacyPlans[] = [
                        'company_id' => $company->id,
                        'legacy_id' => $legacy->id,
                        'legacy_plan' => $legacy->plan,
                    ];
                }

                if ($canonical !== null) {
                    $planMismatch = $mappedPlan === null || $mappedPlan->id !== $canonical->plan_id;
                    $canonicalExp = optional($canonical->current_period_end)->format('Y-m-d');
                    $legacyExp = optional($legacy->expires_at)->format('Y-m-d');
                    $expiryMismatch = $legacyExp !== null && $canonicalExp !== $legacyExp;
                    if ($planMismatch || $expiryMismatch) {
                        $driftedCompanyVsLegacy[] = [
                            'company_id' => $company->id,
                            'canonical_id' => $canonical->id,
                            'canonical_plan_code' => $canonical->plan?->code,
                            'canonical_period_end' => $canonicalExp,
                            'legacy_id' => $legacy->id,
                            'legacy_plan' => $legacy->plan,
                            'legacy_expires_at' => $legacyExp,
                        ];
                    }
                }
            }
        }

        return [
            'read_only' => true,
            'ambiguous_legacy_count' => count($ambiguousLegacy),
            'drifted_count' => count($driftedCompanyVsLegacy),
            'unmapped_legacy_count' => count($unmappedLegacyPlans),
            'ambiguous_legacy' => $ambiguousLegacy,
            'drifted_company_vs_legacy' => $driftedCompanyVsLegacy,
            'unmapped_legacy_plans' => $unmappedLegacyPlans,
        ];
    }
}
