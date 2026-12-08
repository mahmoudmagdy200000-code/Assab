<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\Cashier\Models\Cashier;
use Modules\Shift\Enums\ShiftStatus;
use Modules\Shift\Models\CashierShift;
use Modules\Shift\Models\Shift;
use Modules\Shift\Models\ShiftVarianceDetail;
use Tests\TestCase;

class ShiftVarianceDetailsAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_same_branch_manager_can_read_recorded_variance_details(): void
    {
        [$branch, $manager, $cashier, $shift] = $this->shiftWithVariance();

        $this->actingAs($manager, 'sanctum')
            ->getJson("/api/v1/branch-manager/shifts/{$shift->id}/variance")
            ->assertOk()
            ->assertJsonPath('data.has_variance', true)
            ->assertJsonPath('data.variance_recorded', true)
            ->assertJsonPath('data.variance.responsibility_type', 'self')
            ->assertJsonPath('data.variance.current_cashier_amount', 10)
            ->assertJsonPath('data.variance.reason', 'counted cash exceeded expected cash');
    }

    public function test_same_branch_manager_can_read_nonzero_variance_when_no_responsibility_rows_exist(): void
    {
        [, $manager, , $shift] = $this->shiftWithVariance(recordDetails: false);

        $this->actingAs($manager, 'sanctum')
            ->getJson("/api/v1/branch-manager/shifts/{$shift->id}/variance")
            ->assertOk()
            ->assertJsonPath('data.has_variance', true)
            ->assertJsonPath('data.variance_recorded', false)
            ->assertJsonPath('data.variance', null);
    }

    public function test_missing_shift_variance_details_returns_not_found(): void
    {
        $branch = Branch::factory()->create();
        $manager = BranchManager::factory()->create(['branch_id' => $branch->id]);

        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/v1/branch-manager/shifts/'.Str::uuid().'/variance')
            ->assertNotFound();
    }

    public function test_branch_manager_cannot_read_variance_details_from_another_branch(): void
    {
        [, , , $shift] = $this->shiftWithVariance();
        $otherBranch = Branch::factory()->create();
        $otherManager = BranchManager::factory()->create(['branch_id' => $otherBranch->id]);

        $this->actingAs($otherManager, 'sanctum')
            ->getJson("/api/v1/branch-manager/shifts/{$shift->id}/variance")
            ->assertForbidden();
    }

    public function test_cashier_can_read_own_or_assigned_variance_but_unrelated_cashier_cannot(): void
    {
        [$branch, , $owner, $shift] = $this->shiftWithVariance();
        $assignedCashier = Cashier::factory()->create(['branch_id' => $branch->id]);
        ShiftVarianceDetail::create([
            'cashier_shift_id' => $shift->id,
            'variance_amount' => 10,
            'variance_type' => 'over',
            'responsibility_type' => 'self_and_others',
            'responsible_cashier_id' => $assignedCashier->id,
            'assigned_amount' => 2,
            'reason' => 'shared responsibility',
            'supporting_files' => [],
        ]);
        $otherCashier = Cashier::factory()->create(['branch_id' => $branch->id]);

        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/v1/branch-manager/shifts/{$shift->id}/variance")
            ->assertOk()
            ->assertJsonPath('data.variance_recorded', true);

        $this->actingAs($assignedCashier, 'sanctum')
            ->getJson("/api/v1/branch-manager/shifts/{$shift->id}/variance")
            ->assertOk()
            ->assertJsonPath('data.variance_recorded', true);

        $this->actingAs($otherCashier, 'sanctum')
            ->getJson("/api/v1/branch-manager/shifts/{$shift->id}/variance")
            ->assertForbidden();
    }

    /** @return array{Branch, BranchManager, Cashier, CashierShift} */
    private function shiftWithVariance(bool $recordDetails = true): array
    {
        $branch = Branch::factory()->create();
        $manager = BranchManager::factory()->create(['branch_id' => $branch->id]);
        $cashier = Cashier::factory()->create([
            'branch_id' => $branch->id,
            'created_by' => $manager->id,
        ]);
        $template = Shift::factory()->create(['branch_id' => $branch->id]);
        $shift = CashierShift::factory()->create([
            'cashier_id' => $cashier->id,
            'shift_id' => $template->id,
            'shift_date' => today()->toDateString(),
            'status' => ShiftStatus::COMPLETED,
            'total_sales' => 100,
            'cash_collected' => 90,
            'card_payments' => 0,
            'variance' => 10,
        ]);
        if ($recordDetails) {
            ShiftVarianceDetail::create([
                'cashier_shift_id' => $shift->id,
                'variance_amount' => 10,
                'variance_type' => 'over',
                'responsibility_type' => 'self',
                'responsible_cashier_id' => $cashier->id,
                'assigned_amount' => 10,
                'reason' => 'counted cash exceeded expected cash',
                'supporting_files' => [],
            ]);
        }

        return [$branch, $manager, $cashier, $shift];
    }
}
