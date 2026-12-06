<?php

namespace Tests\Support;

use Illuminate\Support\Str;
use Modules\BranchManagers\Models\BranchManager;
use Modules\Cashier\Models\Cashier;
use Modules\Shift\Models\CashierShift;
use Modules\Shift\Models\ShiftLiabilityAllocation;
use Modules\Shift\Services\CashierShiftStartService;
use Modules\Shift\Services\ShiftReportRevisionService;

trait ApprovesCashierShortages
{
    private function approveCashierShortage(CashierShift $shift, Cashier $cashier, BranchManager $manager): void
    {
        app(CashierShiftStartService::class)->startShift($shift);
        $this->actingAs($cashier, 'sanctum')
            ->postJson("/api/v1/cashier/shifts/{$shift->id}/end", [
                'total_sales' => '20.00',
                'cash_collected' => '0.00',
                'card_payments' => '0.00',
                'counted_cash' => '0.00',
                'shortage_allocations' => [[
                    'responsible_type' => 'cashier',
                    'responsible_id' => $cashier->id,
                    'amount' => '20.00',
                ]],
            ], ['Idempotency-Key' => (string) Str::uuid()])->assertOk();

        $revision = app(ShiftReportRevisionService::class)->currentCashierRevision($shift);
        $allocation = ShiftLiabilityAllocation::where('cashier_shift_id', $shift->id)->sole();
        $this->actingAs($manager, 'sanctum')
            ->postJson("/api/v1/branch-manager/shifts/{$shift->id}/liability/approve", [
                'version' => $allocation->version,
                'expected_revision' => $revision->revision_number,
            ], ['Idempotency-Key' => (string) Str::uuid()])->assertOk();

        $this->assertSame('approved', $allocation->fresh()->manager_approval_status);
    }
}
