<?php

namespace Modules\Admin\Console\Commands;

use Illuminate\Console\Command;
use Modules\Admin\Models\AsabSubscription;
use Modules\Admin\Models\CompanySubscription;
use Modules\Admin\Services\AsabSubscriptionService;
use Modules\Admin\Services\NotificationService;
use Modules\Admin\Services\RealtimeBroadcaster;

/**
 * Daily check that flags subscriptions nearing expiry and notifies affected
 * company/platform admins while respecting reminder_enabled and using
 * CompanySubscription as authoritative for company-level expiry dates.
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

        $canonicalCompanyIds = CompanySubscription::withoutGlobalScopes()
            ->whereNotNull('company_id')
            ->pluck('company_id')
            ->flip()
            ->all();

        $suppressedCompanyIds = AsabSubscription::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereNull('brand_id')
            ->whereNull('restaurant_id')
            ->where('reminder_enabled', false)
            ->whereNotNull('company_id')
            ->pluck('company_id')
            ->flip()
            ->all();

        // 1. Canonical CompanySubscription is authoritative for company-level expiry
        CompanySubscription::withoutGlobalScopes()
            ->with('plan')
            ->whereNotNull('current_period_end')
            ->where('current_period_end', '>=', $now)
            ->where('current_period_end', '<=', $cutoff)
            ->whereIn('status', ['active', 'warning'])
            ->chunkById(100, function ($subs) use ($notifications, &$count, $suppressedCompanyIds) {
                foreach ($subs as $sub) {
                    if ($sub->company_id && isset($suppressedCompanyIds[$sub->company_id])) {
                        continue;
                    }
                    $daysLeft = AsabSubscriptionService::daysUntil($sub->current_period_end) ?? 0;
                    $sub->update(['days_remaining' => $daysLeft]);
                    if ($sub->company_id) {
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

        // 2. Legacy-only company rows & isolated brand/restaurant rows
        AsabSubscription::query()
            ->where('reminder_enabled', true)
            ->whereNotNull('expires_at')
            ->where('expires_at', '>=', $now)
            ->where('expires_at', '<=', $cutoff)
            ->whereIn('status', ['active', 'warning'])
            ->chunkById(100, function ($subs) use ($rt, $notifications, &$count, $canonicalCompanyIds) {
                foreach ($subs as $sub) {
                    $isCompanyLevel = $sub->brand_id === null && $sub->restaurant_id === null;
                    if ($isCompanyLevel && $sub->company_id && isset($canonicalCompanyIds[$sub->company_id])) {
                        // Canonical CompanySubscription owns company-level expiry notifications.
                        continue;
                    }

                    $daysLeft = AsabSubscriptionService::daysUntil($sub->expires_at) ?? 0;
                    $sub->update(['days_left' => $daysLeft, 'status' => $daysLeft <= 3 ? 'danger' : 'warning']);
                    $rt->subscriptionExpiring($sub, $daysLeft);

                    if ($isCompanyLevel && $sub->company_id) {
                        $ambiguous = AsabSubscription::withoutGlobalScopes()
                            ->whereNull('deleted_at')
                            ->where('company_id', $sub->company_id)
                            ->whereNull('brand_id')
                            ->whereNull('restaurant_id')
                            ->count() > 1;
                        if (! $ambiguous) {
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
                    }
                    $count++;
                }
            });

        $this->info("ASAB: {$count} expiring subscription(s) processed.");

        return self::SUCCESS;
    }
}
