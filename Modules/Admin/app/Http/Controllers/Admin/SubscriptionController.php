<?php

namespace Modules\Admin\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Http\Controllers\AsabController;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabBrandPackage;
use Modules\Admin\Models\AsabSubscription;
use Modules\Admin\Models\CompanyModule;
use Modules\Admin\Services\AsabSubscriptionService;
use Modules\Admin\Services\SubscriptionSourceResolver;

class SubscriptionController extends AsabController
{
    public function __construct(
        private readonly AsabSubscriptionService $subs,
        private readonly SubscriptionSourceResolver $resolver,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return $this->run(function () use ($request) {
            $q = AsabSubscription::query();
            if ($status = $request->query('status')) {
                $q->where('status', $status);
            }
            $subs = $q->orderBy('expires_at')->get();
            $map = $this->subs->restaurantsByBrand($subs);

            return $this->listResponse($subs->map(fn ($s) => $this->subs->present($s, $map))->all());
        });
    }

    public function restaurants(): JsonResponse
    {
        return $this->run(function () {
            $subs = AsabSubscription::query()->whereNotNull('restaurant_id')->orderBy('expires_at')->get();
            $restaurants = \Modules\Admin\Models\AsabRestaurant::whereIn('id', $subs->pluck('restaurant_id')->filter())->get()->keyBy('id');
            $brands = AsabBrand::whereIn('id', $subs->pluck('brand_id')->filter())->get()->keyBy('id');
            $map = $this->subs->restaurantsByBrand($subs);

            return $this->listResponse($subs->map(function ($s) use ($restaurants, $brands, $map) {
                $base = $this->subs->present($s, $map);
                $base['restaurantName'] = optional($restaurants->get($s->restaurant_id))->name;
                $base['brandName'] = optional($brands->get($s->brand_id))->name;

                return $base;
            })->all());
        });
    }

    /**
     * POST /admin/subscriptions — create a brand subscription (Admin dashboard
     * contract batch 1, A4). Legacy aliases are mapped to package codes before
     * validating against asab_brand_packages; name/price come from the table
     * (WS6), falling back to the legacy catalog while it is unseeded.
     */
    public function store(Request $request): JsonResponse
    {
        return $this->run(function () use ($request) {
            $request->merge(['plan' => AsabBrandPackage::resolveCode((string) $request->input('plan', ''))]);
            $data = $request->validate([
                'brandId' => 'required|string',
                'plan' => ['required', 'string', AsabBrandPackage::codeRule()],
                'startDate' => 'sometimes|date',
                'months' => 'required|integer|min:1|max:36',
                'monthlyPrice' => 'sometimes|integer|min:0',
                'reminderEnabled' => 'sometimes|boolean',
                'modules' => 'sometimes|array',
                'modules.*' => 'string',
            ]);

            $sub = DB::transaction(function () use ($data) {
                $brand = AsabBrand::where('id', $data['brandId'])->lockForUpdate()->firstOrFail();
                $exists = AsabSubscription::where('brand_id', $brand->id)
                    ->whereIn('status', ['active', 'warning', 'danger'])
                    ->exists();
                if ($exists) {
                    throw new AsabException(
                        'ACTIVE_SUBSCRIPTION_EXISTS',
                        'Brand already has an active subscription.',
                        'العلامة التجارية لديها اشتراك نشط بالفعل',
                        409,
                    );
                }

                $package = AsabBrandPackage::catalogEntry($data['plan']);
                $plan = $package['name'];
                $price = $data['monthlyPrice'] ?? $package['price'];
                $start = isset($data['startDate']) ? Carbon::parse($data['startDate']) : now();
                $expires = $start->copy()->addMonths((int) $data['months']);

                return AsabSubscription::create([
                    'company_id' => $brand->company_id,
                    'brand_id' => $brand->id,
                    'plan' => $plan,
                    'status' => 'active',
                    'expires_at' => $expires,
                    'days_left' => (int) now()->diffInDays($expires),
                    'monthly_price' => $price,
                    'reminder_enabled' => $data['reminderEnabled'] ?? true,
                    'modules' => $data['modules'] ?? [],
                ]);
            });

            return $this->created($this->present($sub));
        });
    }

    /** PATCH /admin/subscriptions/{id}/modules (Admin dashboard contract batch 1, A5). */
    public function updateModules(Request $request, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $data = $request->validate(['modules' => 'required|array', 'modules.*' => 'string']);
            $fresh = DB::transaction(function () use ($id, $data) {
                $sub = AsabSubscription::where('id', $id)->lockForUpdate()->firstOrFail();
                $sub->update(['modules' => $data['modules']]);
                if ($sub->brand_id === null && $sub->restaurant_id === null && $sub->company_id) {
                    $keys = $data['modules'];
                    CompanyModule::withoutGlobalScopes()->where('company_id', $sub->company_id)->get()->each(function (CompanyModule $m) use ($keys) {
                        $enabled = in_array($m->module_key, $keys, true);
                        $m->update(['is_in_plan' => $enabled, 'is_active' => $enabled ? $m->is_active : false]);
                    });
                }

                return $sub->fresh();
            });

            return $this->ok($this->subs->present($fresh));
        });
    }

    public function renew(Request $request, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $sub = AsabSubscription::findOrFail($id);
            $fresh = $this->subs->renew($sub, (int) $request->input('months', 12));

            return $this->ok($this->subs->present($fresh));
        });
    }

    public function changePlan(Request $request, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            // Doc §1.5c + WS6: legacy Arabic aliases map to package codes, then
            // the code is validated against asab_brand_packages (non-breaking).
            $request->merge(['plan' => AsabBrandPackage::resolveCode((string) $request->input('plan', ''))]);
            $data = $request->validate(['plan' => ['required', 'string', AsabBrandPackage::codeRule()]]);
            $fresh = DB::transaction(function () use ($id, $data) {
                $sub = AsabSubscription::where('id', $id)->lockForUpdate()->firstOrFail();
                $package = AsabBrandPackage::catalogEntry($data['plan']);
                $plan = $package['name'];
                $price = $package['price'] ?? $sub->monthly_price;

                $mappedPlan = null;
                if ($sub->brand_id === null && $sub->restaurant_id === null && $sub->company_id) {
                    $mappedPlan = $this->resolver->resolveExactPlanForLabel($data['plan'])
                        ?? $this->resolver->resolveExactPlanForLabel($plan);
                    if ($mappedPlan === null) {
                        throw new AsabException(
                            'CATALOG_PLAN_UNMAPPED',
                            'Target plan is not mapped in the company plan catalog.',
                            'الخطة غير مطابقة في كتالوج خطط الشركات',
                            422,
                        );
                    }
                }

                $previousPlanLabel = (string) $sub->plan;
                $sub->update(['plan' => $plan, 'monthly_price' => $price]);
                $fresh = $sub->fresh();
                if ($mappedPlan !== null) {
                    $this->resolver->syncCompanySubscriptionFromLegacy($fresh, 'plan', $mappedPlan, $previousPlanLabel);
                }

                return $fresh;
            });

            return $this->ok($this->subs->present($fresh));
        });
    }

    public function toggleAutoReminder(Request $request, string $id): JsonResponse
    {
        return $this->run(function () use ($request, $id) {
            $data = $request->validate(['enabled' => 'required|boolean']);
            $sub = AsabSubscription::findOrFail($id);
            $sub->update(['reminder_enabled' => $data['enabled']]);

            return $this->ok($this->subs->present($sub->fresh()));
        });
    }

    public function suspend(string $id): JsonResponse
    {
        return $this->setStatus($id, 'expired');
    }

    public function activate(string $id): JsonResponse
    {
        return $this->setStatus($id, 'active');
    }

    private function setStatus(string $id, string $status): JsonResponse
    {
        return $this->run(function () use ($id, $status) {
            $fresh = DB::transaction(function () use ($id, $status) {
                $sub = AsabSubscription::whereNull('deleted_at')->where('id', $id)->lockForUpdate()->firstOrFail();
                if ($status === 'active') {
                    $this->subs->assertNoDuplicateActiveInSameScope($sub);
                }
                $sub->update(['status' => $status]);
                $fresh = $sub->fresh();
                $this->resolver->syncCompanySubscriptionFromLegacy($fresh, 'status');

                return $fresh;
            });

            return $this->ok($this->subs->present($fresh));
        });
    }

    private function present(AsabSubscription $s): array
    {
        return $this->subs->present($s, $this->subs->restaurantsByBrand([$s]));
    }
}
