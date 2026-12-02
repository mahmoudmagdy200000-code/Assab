<?php

namespace Modules\Admin\Console\Commands;

use Illuminate\Console\Command;
use Modules\Admin\Models\AsabSubscription;
use Modules\Admin\Models\CompanySubscription;
use Modules\Admin\Services\AsabSubscriptionService;
use Modules\Admin\Services\NotificationService;
use Modules\Admin\Services\RealtimeBroadcaster;

/**
 * Daily check that flags subscriptions nearing expiry, recomputes days_left,
 * broadcasts `subscription.expiring` (BACKEND_API_SPEC.md §8) and notifies the
 * company/platform admins of each affected company (respecting reminder_enabled).
 */
class CheckExpiringSubscriptions extends Command
{
    protected $signature = 'asab:subscriptions-expiry {--days=7 : Threshold in days}';

    protected $description = 'Broadcast subscription.expiring for subscriptions within the threshold';

    public function handle(RealtimeBroadcaster $rt, NotificationService $notifications): int
    {
        $threshold = (int) $this->option('days');
        $now = now();
        $cutoff = $now->copy()->addDays($threshold);
        $count = 0;
        $notifiedCompanyIds = [];

        $suppressedCompanyIds = AsabSubscription::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereNull('brand_id')
            ->whereNull('restaurant_id')
            ->where('reminder_enabled', false)
            ->whereNotNull('company_id')
            ->pluck('company_id')
            ->flip()
            ->all();

        AsabSubscription::query()
            ->where('reminder_enabled', true)
            ->whereNotNull('expires_at')
            ->where('expires_at', '>=', $now)
            ->where('expires_at', '<=', $cutoff)
            ->whereIn('status', ['active', 'warning'])
            ->chunkById(100, function ($subs) use ($rt, $notifications, &$count, &$notifiedCompanyIds) {
                foreach ($subs as $sub) {
                    $daysLeft = AsabSubscriptionService::daysUntil($sub->expires_at) ?? 0;
                    $sub->update(['days_left' => $daysLeft, 'status' => $daysLeft <= 3 ? 'danger' : 'warning']);

                    $rt->subscriptionExpiring($sub, $daysLeft);

                    if ($sub->company_id && $sub->brand_id === null && $sub->restaurant_id === null) {
                        $notifiedCompanyIds[$sub->company_id] = true;
                        $notifications->pushToRole(
                            $sub->company_id, 'company-admin', 'subscription.expiring',
                            'اشتراك على وشك الانتهاء', "يتبقى {$daysLeft} يوم — الخطة: {$sub->plan}",
                            null, ['type' => 'subscription', 'id' => $sub->id],
                        );
                        $notifications->pushToRole(
                            $sub->company_id, 'admin', 'subscription.expiring',
                            'اشتراك على وشك الانتهاء', "يتبقى {$daysLeft} يوم — الخطة: {$sub->plan}",
                            null, ['type' => 'subscription', 'id' => $sub->id],
                        );
                    }
                    $count++;
                }
            });

        CompanySubscription::withoutGlobalScopes()
            ->with('plan')
            ->whereNotNull('current_period_end')
            ->where('current_period_end', '>=', $now)
            ->where('current_period_end', '<=', $cutoff)
            ->whereIn('status', ['active', 'warning'])
            ->chunkById(100, function ($subs) use ($notifications, &$count, &$notifiedCompanyIds, $suppressedCompanyIds) {
                foreach ($subs as $sub) {
                    if ($sub->company_id && isset($suppressedCompanyIds[$sub->company_id])) {
                        continue;
                    }
                    $daysLeft = AsabSubscriptionService::daysUntil($sub->current_period_end) ?? 0;
                    $sub->update(['days_remaining' => $daysLeft]);
                    if ($sub->company_id && ! isset($notifiedCompanyIds[$sub->company_id])) {
                        $notifiedCompanyIds[$sub->company_id] = true;
                        $planLabel = $sub->plan?->name_ar ?? $sub->plan?->code ?? '—';
                        $notifications->pushToRole(
                            $sub->company_id, 'company-admin', 'subscription.expiring',
                            'اشتراك على وشك الانتهاء', "يتبقى {$daysLeft} يوم — الخطة: {$planLabel}",
                            null, ['type' => 'subscription', 'id' => $sub->id],
                        );
                    }
                    $count++;
                }
            });

        $this->info("ASAB: {$count} expiring subscription(s) processed.");

        return self::SUCCESS;
    }
}
