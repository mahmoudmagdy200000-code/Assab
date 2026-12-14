<?php

namespace Modules\Notification\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Modules\Cashier\Events\CashierActivatedEvent;
use Modules\Cashier\Events\CashierCreatedEvent;
use Modules\Cashier\Events\CashierDeactivatedEvent;
use Modules\Notification\Contracts\NotificationServiceInterface;
use Modules\Notification\Enums\NotificationType;
use Modules\Shift\Enums\HandoverStatus;
use Modules\Shift\Enums\ShiftStatus;
use Modules\Shift\Models\CashierShift;
use Modules\Shift\Models\CashierShiftHandover;
use Modules\Custody\Models\CashierCustodyTransaction;

/**
 * Cashier account lifecycle → push/in-app.
 *
 * The created event carries the generated default password; it is deliberately
 * NOT forwarded into the notification payload. A push payload lands in the OS
 * notification log and in FCM's delivery pipeline — credentials must travel over
 * the credential channel only.
 */
class CashierAccountNotificationListener implements ShouldQueue
{
    use InteractsWithQueue;

    public function __construct(
        private readonly NotificationServiceInterface $notificationService
    ) {}

    public function handle(CashierCreatedEvent|CashierActivatedEvent|CashierDeactivatedEvent $event): void
    {
        $cashier = $event->cashier;

        $payload = [
            'cashier_id' => $cashier->id,
            'cashier_name' => $cashier->name,
            'branch_id' => $cashier->branch_id,
        ];

        match (true) {
            $event instanceof CashierCreatedEvent => $this->notificationService->send(
                $cashier,
                NotificationType::CASHIER_ACCOUNT_CREATED,
                $payload
            ),
            $event instanceof CashierActivatedEvent => $this->notificationService->send(
                $cashier,
                NotificationType::CASHIER_ACCOUNT_ACTIVATED,
                $payload
            ),
            $event instanceof CashierDeactivatedEvent => $this->onDeactivated($cashier, $payload),
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function onDeactivated(object $cashier, array $payload): void
    {
        $this->notificationService->send(
            $cashier,
            NotificationType::CASHIER_ACCOUNT_DEACTIVATED,
            $payload
        );

        // The branch manager owns the roster; a deactivation they did not
        // trigger themselves is something they need to see.
        if ($cashier->branch_id) {
            $branchManagerPayload = $payload;
            if ($this->hasPendingObligations($cashier, (string) $cashier->branch_id)) {
                // This is only a review signal. Financial records remain visible
                // through their existing authorization checks; don't copy amounts
                // or historical detail into a broad account-lifecycle notice.
                $branchManagerPayload['requires_obligation_review'] = true;
            }

            $this->notificationService->sendToRole(
                'branch_manager',
                NotificationType::CASHIER_ACCOUNT_DEACTIVATED,
                $branchManagerPayload,
                null,
                $cashier->branch_id
            );
        }
    }

    /**
     * Report open obligations to the existing branch-manager notification scope.
     * This is informational only: it does not assign, settle, or move any balance.
     */
    private function hasPendingObligations(object $cashier, string $authorizedBranchId): bool
    {
        $hasPendingHandover = CashierShiftHandover::query()
            ->whereHas('cashierShift', fn ($query) => $query
                ->where('cashier_id', $cashier->id)
                ->whereHas('shift', fn ($shift) => $shift->where('branch_id', $authorizedBranchId)))
            ->active()
            ->whereIn('status', [HandoverStatus::PENDING->value, HandoverStatus::REJECTED->value])
            ->exists();

        $branchShiftIds = CashierShift::query()
            ->where('cashier_id', $cashier->id)
            ->whereHas('shift', fn ($query) => $query->where('branch_id', $authorizedBranchId))
            ->select('id');
        $branchHandoverIds = CashierShiftHandover::query()
            ->whereHas('cashierShift', fn ($query) => $query
                ->where('cashier_id', $cashier->id)
                ->whereHas('shift', fn ($shift) => $shift->where('branch_id', $authorizedBranchId)))
            ->select('id');
        $balance = CashierCustodyTransaction::query()
            ->where('cashier_id', $cashier->id)
            ->where(function ($query) use ($branchShiftIds, $branchHandoverIds) {
                $query->whereIn('related_shift_id', $branchShiftIds)
                    ->orWhereIn('related_handover_id', $branchHandoverIds);
            })
            ->selectRaw('SUM(CASE WHEN is_cash_in = 1 THEN amount ELSE -amount END) as balance')
            ->value('balance');
        $hasCustodyBalance = round((float) ($balance ?? 0), 2) !== 0.0;
        $hasRunningShift = CashierShift::query()
            ->where('cashier_id', $cashier->id)
            ->whereHas('shift', fn ($query) => $query->where('branch_id', $authorizedBranchId))
            ->where('status', ShiftStatus::IN_PROGRESS->value)
            ->exists();

        return $hasPendingHandover || $hasCustodyBalance || $hasRunningShift;
    }
}
