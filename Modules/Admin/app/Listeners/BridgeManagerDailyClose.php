<?php

namespace Modules\Admin\Listeners;

use App\Support\ShiftFinancialCalculator;
use Illuminate\Support\Facades\DB;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\Operation;
use Modules\Admin\Services\BranchHierarchyLinker;
use Modules\Admin\Services\OperationFactory;
use Modules\Branch\Models\Branch;
use Modules\Shift\Events\DailyReportSubmittedEvent;

/**
 * FR-SAL — the manager's end-of-day sales sheet reaches the accountant. The
 * mobile daily close only lived in `branch_manager_shifts`; the المبيعات screen
 * lists `module_key='sales'` operations, so without this bridge the sheet
 * "بعت المبيعات ومجتش للمحاسب". Mints one sales operation per manager daily
 * close (guarded by payload.managerShiftId), origin='mobile'.
 */
class BridgeManagerDailyClose
{
    public function __construct(
        private readonly OperationFactory $factory,
        private readonly BranchHierarchyLinker $branches,
        private readonly \Psr\Log\LoggerInterface $log,
    ) {}

    public function handle(DailyReportSubmittedEvent $event): void
    {
        DB::transaction(function () use ($event): void {
            // The source report row serializes this projection's duplicate check
            // with the operation insert below.
            $shift = app(\Modules\Shift\Services\ShiftReportReviewService::class)->lockDay($event->managerShift);
            $this->bridge($shift);
        });
    }

    private function bridge(\Modules\Shift\Models\BranchManagerShift $shift): void
    {
        $branch = Branch::whereKey($shift->branch_id)->first();
        if ($branch === null) {
            return;
        }

        // Heal the branch's ASAB tags so a scoped accountant sees the operation
        // (same reasoning as the cashier shift bridge).
        $this->branches->ensure($branch);
        $branch->refresh();

        if ($branch->asab_company_id === null) {
            $this->log->warning('daily-close-bridge: skipped — branch has no ASAB company link', [
                'manager_shift_id' => $shift->id, 'branch_id' => $shift->branch_id,
                'reason' => 'BRANCH_NOT_LINKED',
                'fix' => 'php artisan asab:bridge-backfill (links branches), then resubmit the daily report',
            ]);

            return;
        }

        $submittedDayRevisionId = app(\Modules\Shift\Services\ShiftReportRevisionService::class)->currentManagerRevision($shift)?->id;
        $memberSourceIds = DB::table('shift_liability_daily_locks')
            ->where('branch_manager_shift_id', $shift->id)
            ->whereNull('released_at')
            ->whereNull('superseded_at')
            ->orderBy('cashier_shift_id')
            ->pluck('cashier_shift_id')
            ->all();

        // Stamp initial accountant_review phase on eligible member SHF operations
        // even if the SAL operation was already bridged, without overwriting active phases.
        $this->initializeMemberShiftReviewPhase(
            $shift,
            (string) $branch->asab_company_id,
            $memberSourceIds,
            $submittedDayRevisionId,
        );

        $alreadyBridged = Operation::where('module_key', 'sales')
            ->where('payload->managerShiftId', $shift->id)
            ->exists();
        if ($alreadyBridged) {
            return;
        }

        $actor = $this->systemActor($branch->asab_company_id);
        if ($actor === null) {
            $this->log->warning('daily-close-bridge: skipped — company has no ASAB user to attribute the operation to', [
                'manager_shift_id' => $shift->id, 'company_id' => $branch->asab_company_id,
                'reason' => 'NO_ASAB_ACTOR',
            ]);

            return;
        }

        $shift->loadMissing('branchManager:id,name');

        $payload = [
            'date' => $shift->shift_date?->format('Y-m-d'),
            'managerShiftId' => $shift->id,
            'managerName' => $shift->branchManager?->name,
            'totalHalalas' => $this->toHalalas($shift->total_sales),
            'totalSalesHalalas' => $this->toHalalas($shift->total_sales),
            'cashHalalas' => $this->toHalalas($shift->cash_collected),
            'cardHalalas' => $this->toHalalas($shift->card_payments),
            'appsHalalas' => $this->toHalalas($shift->aggregator_payments),
            'varianceHalalas' => $this->toHalalas($shift->variance),
            'notes' => $shift->daily_report_notes,
            'pkg6Review' => [
                'phase' => 'accountant_review',
                'submitted_day_revision_id' => $submittedDayRevisionId,
                'member_source_ids' => $memberSourceIds,
            ],
        ];

        $this->factory->createFromUpload(
            'sales',
            $payload,
            $actor,
            $shift->branch_id,
            $payload['totalHalalas'],
            'mobile',
            'mobile_app',
            operationDate: $payload['date'],
        );
    }

    /**
     * Initialize reportReview (`payload['pkg6Review']`) on each scoped pending
     * member cashier shift operation when the manager's workday report is
     * submitted. Never overwrites existing phases or guesses ambiguous mappings.
     *
     * @param  array<int, string>  $memberSourceIds
     */
    private function initializeMemberShiftReviewPhase(
        \Modules\Shift\Models\BranchManagerShift $shift,
        string $companyId,
        array $memberSourceIds,
        ?string $submittedDayRevisionId,
    ): void {
        if (! $shift->daily_report_submitted || $memberSourceIds === []) {
            return;
        }

        foreach (array_values(array_unique(array_map('strval', $memberSourceIds))) as $memberSourceId) {
            if ($memberSourceId === '') {
                continue;
            }

            $adminIds = DB::table('asab_shifts')
                ->where('legacy_shift_id', $memberSourceId)
                ->where('company_id', $companyId)
                ->where('branch_id', $shift->branch_id)
                ->where('role', 'cashier')
                ->pluck('id');

            if ($adminIds->isEmpty()) {
                continue;
            }

            $operations = Operation::query()
                ->where('module_key', 'shifts')
                ->where('company_id', $companyId)
                ->where('branch_id', $shift->branch_id)
                ->whereNull('corrective_ref_id')
                ->where(fn ($query) => $query
                    ->whereIn('payload->shiftId', $adminIds)
                    ->orWhereIn('source_id', $adminIds)
                    ->orWhere('payload->legacyShiftId', $memberSourceId))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($operations->count() !== 1) {
                continue;
            }

            $operation = $operations->first();
            $payload = is_array($operation->payload) ? $operation->payload : [];
            $existingReview = is_array($payload['pkg6Review'] ?? null) ? $payload['pkg6Review'] : [];

            if ($operation->status !== Operation::STATUS_PENDING || is_string($existingReview['phase'] ?? null)) {
                continue;
            }

            $projected = app(\Modules\Shift\Services\ShiftReportReviewService::class)
                ->resolveAccountantReviewProjection($operation, lock: true);
            if ($projected === null) {
                continue;
            }

            if ($submittedDayRevisionId !== null) {
                $projected['submitted_day_revision_id'] = $submittedDayRevisionId;
            }

            $payload['pkg6Review'] = array_merge($existingReview, $projected);
            $operation->update(['payload' => $payload]);
        }
    }

    private function systemActor(string $companyId): ?AsabUser
    {
        return AsabUser::where('company_id', $companyId)
            ->whereHas('roleAssignments', fn ($q) => $q->whereIn('role_key', ['accountant', 'head', 'admin']))
            ->orderBy('created_at')
            ->first()
            ?? AsabUser::where('company_id', $companyId)->orderBy('created_at')->first();
    }

    private function toHalalas(mixed $sar): int
    {
        return ShiftFinancialCalculator::storedSarToHalalas($sar);
    }
}
