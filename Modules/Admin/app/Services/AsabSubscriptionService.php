<?php

namespace Modules\Admin\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabRestaurant;
use Modules\Admin\Models\AsabSubscription;

/**
 * Admin-layer subscription mutations (FE completion request §1.1). Shared by the
 * subscription-id endpoints and the per-restaurant renewal so the renewal date
 * math and presenter live in exactly one place (DRY).
 */
class AsabSubscriptionService
{
    public function __construct(private readonly SubscriptionSourceResolver $resolver) {}
    /**
     * Renewal date math, shared by subscription renew and brand-level renew/activate
     * (Admin dashboard contract batch 1, A1/A2) so the "extend from later of now /
     * current expiry" rule lives in exactly one place (DRY).
     *
     * @return array{expires: Carbon, daysLeft: int}
     */
    public function computeRenewal(?Carbon $currentExpiry, int $months = 12): array
    {
        $base = $currentExpiry && $currentExpiry->isFuture() ? $currentExpiry : now();
        $expires = $base->copy()->addMonths(max(1, $months));

        return ['expires' => $expires, 'daysLeft' => self::daysUntil($expires)];
    }

    /**
     * Whole calendar days from today until `$expires`, never negative.
     *
     * Day-boundary math, not a raw diff: an expiry 23 hours out is «يوم واحد»
     * on the card, and Carbon 3's diffInDays returns a SIGNED float, so the old
     * `(int) now()->diffInDays($expires)` truncated 0.96 to 0 on the last day.
     */
    public static function daysUntil(?Carbon $expires): ?int
    {
        if ($expires === null) {
            return null;
        }

        return max(0, (int) now()->startOfDay()->diffInDays($expires->copy()->startOfDay(), false));
    }

    /** Extend a subscription by N months from the later of now / current expiry. */
    public function renew(AsabSubscription $sub, int $months = 12): AsabSubscription
    {
        return DB::transaction(function () use ($sub, $months) {
            $locked = AsabSubscription::whereNull('deleted_at')->where('id', $sub->id)->lockForUpdate()->firstOrFail();
            if (in_array($locked->status, ['expired', 'cancelled', 'suspended'], true)) {
                $this->assertNoDuplicateActiveForScope(
                    $locked->company_id,
                    $locked->brand_id,
                    $locked->restaurant_id,
                    $locked->id,
                );
            }
            $canonical = $this->resolver->assertNoConflictBeforeCompanyLegacyMutation($locked);
            $renewal = $this->computeRenewal($locked->expires_at, $months);
            $locked->update([
                'status' => 'active',
                'expires_at' => $renewal['expires'],
                'days_left' => $renewal['daysLeft'],
            ]);
            $fresh = $locked->fresh();
            $this->resolver->applyTargetedCompanySync($canonical, $fresh, 'renew');

            return $fresh;
        });
    }

    /** Unified duplicate-active check strictly isolated to company, brand, or restaurant scope. */
    public function assertNoDuplicateActiveForScope(
        ?string $companyId,
        ?string $brandId,
        ?string $restaurantId,
        ?string $ignoreId = null,
    ): void {
        $q = AsabSubscription::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('status', ['active', 'warning', 'danger']);

        if ($ignoreId !== null) {
            $q->where('id', '!=', $ignoreId);
        }

        if ($restaurantId !== null) {
            $q->where('restaurant_id', $restaurantId);
        } elseif ($brandId !== null) {
            $q->where('brand_id', $brandId)->whereNull('restaurant_id');
        } elseif ($companyId !== null) {
            $q->where('company_id', $companyId)->whereNull('brand_id')->whereNull('restaurant_id');
        } else {
            return;
        }

        if ($q->lockForUpdate()->exists()) {
            throw new \Modules\Admin\Exceptions\AsabException(
                'ACTIVE_SUBSCRIPTION_EXISTS',
                'An active subscription already exists for this scope.',
                'يوجد اشتراك نشط بالفعل في هذا النطاق',
                409,
            );
        }
    }

    /** Resolve the active subscription owned by a restaurant (newest expiry wins). */
    public function forRestaurant(string $restaurantId): ?AsabSubscription
    {
        return AsabSubscription::where('restaurant_id', $restaurantId)
            ->orderByDesc('expires_at')->first();
    }

    /**
     * Build a brandId => [{id,name}] map for a set of subscriptions in ONE query,
     * so present() can include each subscription's brand restaurants without N+1.
     *
     * @param  iterable<AsabSubscription>  $subs
     * @return array<string, array<int, array{id:string, name:?string}>>
     */
    public function restaurantsByBrand(iterable $subs): array
    {
        $brandIds = collect($subs)->pluck('brand_id')->filter()->unique();
        if ($brandIds->isEmpty()) {
            return [];
        }

        return AsabRestaurant::whereIn('brand_id', $brandIds)->get(['id', 'name', 'brand_id'])
            ->groupBy('brand_id')
            ->map(fn ($group) => $group->map(fn ($r) => ['id' => $r->id, 'name' => $r->name])->values()->all())
            ->all();
    }

    /**
     * @param  array<string, array<int, array{id:string, name:?string}>>  $restaurantsByBrand
     * @return array<string, mixed>
     */
    public function present(AsabSubscription $s, array $restaurantsByBrand = []): array
    {
        return [
            'id' => $s->id,
            'companyId' => $s->company_id,
            'brandId' => $s->brand_id,
            'restaurantId' => $s->restaurant_id,
            'plan' => $s->plan,
            'status' => $s->status,
            'expiresAt' => optional($s->expires_at)->toIso8601String(),
            // The card prints a DATE, and the ISO timestamp rendered raw on it
            // («2026-09-03T15:55:41+03:00» where «03/09/2026» belongs) because
            // the payload carried no date-only field to bind (reported
            // 2026-08-03). Both ship; expiresAt stays for existing consumers.
            'expiresAtDate' => optional($s->expires_at)->toDateString(),
            // Derived from expires_at on every read. `days_left` is a STORED
            // column that only CheckExpiringSubscriptions touches, and only for
            // subscriptions already inside the warning window — so every other
            // row kept printing the count it was created with and never counted
            // down.
            'daysLeft' => self::daysUntil($s->expires_at) ?? $s->days_left,
            'isExpired' => $s->expires_at !== null && $s->expires_at->isPast(),
            'monthlyPrice' => $s->monthly_price,
            'autoRenew' => (bool) $s->auto_renew,
            'reminderEnabled' => (bool) $s->reminder_enabled,
            'modules' => $s->modules ?? [],
            'restaurants' => $restaurantsByBrand[$s->brand_id] ?? [],
        ];
    }

    /** Restaurant-row variant carrying restaurant/brand display names. */
    public function presentWithNames(AsabSubscription $s): array
    {
        return array_merge($this->present($s), [
            'restaurantName' => optional(AsabRestaurant::find($s->restaurant_id))->name,
            'brandName' => optional(AsabBrand::find($s->brand_id))->name,
        ]);
    }
}
