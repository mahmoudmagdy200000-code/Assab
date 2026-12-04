<?php

namespace Modules\Admin\Http\Controllers\Company;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Http\Controllers\AsabController;
use Modules\Admin\Models\CompanySubscription;
use Modules\Admin\Models\Plan;
use Modules\Admin\Services\PlanLimitService;
use Modules\Admin\Services\SubscriptionService;
use Modules\Admin\Services\SubscriptionSourceResolver;
use Modules\Admin\Services\SupportTicketNumberAllocator;

/**
 * Company subscription & plan management (COMPANY_DASHBOARD_API_SPEC.md §5.1.2).
 * Per SUB-01, subscription mutations are restricted to System Admin only.
 */
class SubscriptionController extends AsabController
{
    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly PlanLimitService $limits,
        private readonly SubscriptionSourceResolver $resolver,
    ) {}

    public function show(Request $request): JsonResponse
    {
        return $this->run(function () use ($request) {
            $companyId = $request->user()->company_id;
            $sub = $this->subscriptions->current($companyId);

            return $this->ok([
                'subscription' => $this->presentSub($sub),
                'plan' => $this->presentPlan($sub->plan, $sub->plan_id),
                'usage' => $this->limits->quotas($companyId),
                'nextInvoice' => [
                    'issueDate' => optional($sub->current_period_end)->toIso8601String(),
                    'amountHalalas' => $this->subscriptions->priceFor($sub->plan, $sub->billing_cycle),
                    'currency' => 'SAR',
                ],
            ]);
        });
    }

    public function plans(Request $request): JsonResponse
    {
        return $this->run(function () use ($request) {
            $currentPlanId = $this->resolver->resolvePlanOrFailClosed($request->user()->company_id)?->id;

            $plans = Plan::where('status', 'active')->orderBy('sort_order')->with('features')->get()
                ->map(fn (Plan $p) => $this->presentPlan($p, $currentPlanId))->all();

            return $this->listResponse($plans);
        });
    }

    public function upgrade(Request $request): JsonResponse
    {
        return $this->run(fn () => $this->denySelfServiceMutation());
    }

    public function downgrade(Request $request): JsonResponse
    {
        return $this->run(fn () => $this->denySelfServiceMutation());
    }

    public function cancel(Request $request): JsonResponse
    {
        return $this->run(fn () => $this->denySelfServiceMutation());
    }

    public function reactivate(Request $request): JsonResponse
    {
        return $this->run(fn () => $this->denySelfServiceMutation());
    }

    public function contactSales(Request $request): JsonResponse
    {
        return $this->run(function () use ($request) {
            $data = $request->validate([
                'companySize' => 'sometimes|string|max:80',
                'expectedBranches' => 'sometimes|integer|min:0',
                'message' => 'sometimes|string|max:2000',
            ]);
            app(SupportTicketNumberAllocator::class)->create([
                'company_id' => $request->user()->company_id, 'opened_by_id' => $request->user()->id,
                'category' => 'subscription', 'subject' => 'طلب ترقية لخطة مؤسسي (Enterprise)',
                'body' => $data['message'] ?? 'طلب تواصل مع المبيعات', 'priority' => 'high', 'status' => 'open',
            ]);

            return $this->ok(['accepted' => true], 202);
        });
    }

    public function billingCycle(Request $request): JsonResponse
    {
        return $this->run(fn () => $this->denySelfServiceMutation());
    }

    private function denySelfServiceMutation(): never
    {
        throw new AsabException(
            'SUBSCRIPTION_SELF_SERVICE_DISABLED',
            'Subscription changes are managed by System Admin only (SUB-01).',
            'تعديل الاشتراك متاح لإدارة المنصة فقط',
            403,
        );
    }

    private function presentSub(CompanySubscription $s): array
    {
        return [
            'id' => $s->id, 'companyId' => $s->company_id, 'planId' => $s->plan_id, 'status' => $s->status,
            'billingCycle' => $s->billing_cycle, 'currentPeriodStart' => optional($s->current_period_start)->toIso8601String(),
            'currentPeriodEnd' => optional($s->current_period_end)->toIso8601String(), 'trialEndsAt' => optional($s->trial_ends_at)->toIso8601String(),
            'cancelAtPeriodEnd' => (bool) $s->cancel_at_period_end, 'cancelledAt' => optional($s->cancelled_at)->toIso8601String(),
            'daysRemaining' => $s->days_remaining, 'autoRenew' => (bool) $s->auto_renew, 'contractNumber' => $s->contract_number,
        ];
    }

    private function presentPlan(Plan $p, ?string $currentPlanId): array
    {
        return [
            'id' => $p->id, 'code' => $p->code, 'nameAr' => $p->name_ar, 'nameEn' => $p->name_en,
            'priceMonthlyHalalas' => $p->price_monthly, 'priceAnnualHalalas' => $p->price_annual,
            'annualDiscountPct' => $p->annual_discount_pct,
            'features' => $p->features->map(fn ($f) => ['labelAr' => $f->label_ar, 'labelEn' => $f->label_en, 'isHighlighted' => (bool) $f->is_highlighted])->all(),
            'maxBranches' => $p->max_branches, 'maxUsers' => $p->max_users, 'maxBrands' => $p->max_brands,
            'storageGb' => $p->storage_gb, 'isCurrent' => $p->id === $currentPlanId,
        ];
    }

    private function presentChangeResult(array $r): array
    {
        return [
            'subscription' => $this->presentSub($r['subscription']),
            'change' => ['id' => $r['change']->id, 'changeType' => $r['change']->change_type, 'prorationAmount' => $r['change']->proration_amount],
            'prorationInvoice' => $r['prorationInvoice'] ? ['id' => $r['prorationInvoice']->id, 'publicId' => $r['prorationInvoice']->public_id, 'totalHalalas' => $r['prorationInvoice']->total] : null,
        ];
    }
}
