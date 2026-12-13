<?php

namespace Tests\Feature;

use App\Support\ShiftFinancialCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Aggregator\Models\Aggregator;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\Cashier\Models\Cashier;
use Modules\Custody\Models\CashierCustodyTransaction;
use Modules\Custody\Models\PersonalLedgerTransaction;
use Modules\Shift\Enums\ShiftStatus;
use Modules\Shift\Models\BranchManagerShift;
use Modules\Shift\Models\CashierShift;
use Modules\Shift\Models\CashierShiftHandover;
use Modules\Shift\Models\Shift;
use Modules\Shift\Models\ShiftHandoverReversal;
use Tests\TestCase;

class Wave5ShiftsSalesHandoverTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $company;

    private Branch $branch;

    private BranchManager $manager;

    private Cashier $cashier;

    private Shift $shiftTemplate;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = AsabCompany::create([
            'name' => 'Wave5 Co',
            'plan' => 'Professional',
            'status' => 'active',
        ]);
        $brand = AsabBrand::create([
            'company_id' => $this->company->id,
            'name' => 'Wave5 Brand',
            'sub_status' => 'active',
            'status' => 'active',
        ]);
        $this->branch = Branch::factory()->create([
            'asab_brand_id' => $brand->id,
            'asab_company_id' => $this->company->id,
        ]);
        $this->manager = BranchManager::factory()->create([
            'branch_id' => $this->branch->id,
            'is_active' => true,
            'status' => 'active',
        ]);
        $this->cashier = Cashier::factory()->create([
            'branch_id' => $this->branch->id,
            'created_by' => $this->manager->id,
        ]);
        $this->shiftTemplate = Shift::factory()->create([
            'branch_id' => $this->branch->id,
            'start_time' => '06:00:00',
            'end_time' => '14:00:00',
            'is_active' => true,
        ]);
    }

    private function createCashierShift(ShiftStatus $status = ShiftStatus::IN_PROGRESS): CashierShift
    {
        return CashierShift::create([
            'shift_id' => $this->shiftTemplate->id,
            'cashier_id' => $this->cashier->id,
            'shift_date' => now()->toDateString(),
            'status' => $status,
            'actual_start_time' => $status === ShiftStatus::NOT_STARTED ? null : now()->subHour(),
            'opening_balance' => '0.00',
        ]);
    }

    public function test_branch_manager_shift_update_statistics_tracks_cashier_shift_counts(): void
    {
        $cs1 = $this->createCashierShift(ShiftStatus::IN_PROGRESS);
        $shiftTemplate2 = Shift::factory()->create([
            'branch_id' => $this->branch->id,
            'start_time' => '14:00:00',
            'end_time' => '22:00:00',
            'is_active' => true,
        ]);
        $cs2 = CashierShift::create([
            'shift_id' => $shiftTemplate2->id,
            'cashier_id' => $this->cashier->id,
            'shift_date' => now()->toDateString(),
            'status' => ShiftStatus::NOT_STARTED,
            'opening_balance' => '0.00',
        ]);

        $managerShift = BranchManagerShift::where('branch_manager_id', $this->manager->id)
            ->whereDate('shift_date', now()->toDateString())
            ->first();

        $this->assertNotNull($managerShift);
        $this->assertSame(2, (int) $managerShift->total_cashier_shifts);
        $this->assertSame(0, (int) $managerShift->completed_cashier_shifts);
        $this->assertSame(2, (int) $managerShift->pending_cashier_shifts);

        $cs1->update(['status' => ShiftStatus::COMPLETED, 'actual_end_time' => now()]);
        $managerShift->refresh();

        $this->assertSame(2, (int) $managerShift->total_cashier_shifts);
        $this->assertSame(1, (int) $managerShift->completed_cashier_shifts);
        $this->assertSame(1, (int) $managerShift->pending_cashier_shifts);
    }

    public function test_ac02_delivery_app_sale_115_with_commission_20_keeps_commission_outside_shift(): void
    {
        $aggregator = Aggregator::factory()->create([
            'commission_rate' => 20.00,
        ]);
        $cs = $this->createCashierShift(ShiftStatus::IN_PROGRESS);

        $response = $this->actingAs($this->cashier, 'sanctum')
            ->postJson("/api/v1/cashier/shifts/{$cs->id}/end", [
                'total_sales' => '115.00',
                'cash_collected' => '0.00',
                'card_payments' => '0.00',
                'aggregators' => [
                    ['aggregator_id' => $aggregator->id, 'amount' => '115.00'],
                ],
                'counted_cash' => '0.00',
            ]);

        $response->assertOk();
        $cs->refresh();

        $this->assertSame('115.00', (string) $cs->total_sales);
        $this->assertSame('100.00', (string) $cs->net_sales);
        $this->assertSame('15.00', (string) $cs->vat_amount);
        $this->assertSame(115.0, (float) $cs->salesBreakdown()->sum('amount'));
        $this->assertSame('0.00', (string) $cs->expected_balance);
        $this->assertSame('0.00', (string) $cs->variance);
    }

    public function test_ac46_sub_halala_half_up_rounding_and_over_precision_rejection(): void
    {
        // 10.00 / 1.15 = 8.695652... -> half-up to halala = 8.70, residual VAT = 1.30
        $split1 = ShiftFinancialCalculator::calculateVatInclusiveSales('10.00');
        $this->assertSame('8.70', $split1['net']);
        $this->assertSame('1.30', $split1['vat']);
        $this->assertTrue($split1['net_rounded']);

        // 11.51 / 1.15 = 10.008695... -> half-up to halala = 10.01, residual VAT = 1.50
        $split2 = ShiftFinancialCalculator::calculateVatInclusiveSales('11.51');
        $this->assertSame('10.01', $split2['net']);
        $this->assertSame('1.50', $split2['vat']);
        $this->assertTrue($split2['net_rounded']);

        $this->expectException(InvalidArgumentException::class);
        ShiftFinancialCalculator::sarToHalalas('10.005');
    }

    public function test_ac20_ac48_ac49_ac50_manager_handover_reversal_48_to_480(): void
    {
        $cs = $this->createCashierShift(ShiftStatus::IN_PROGRESS);

        // Cashier ends shift with 480.00 cash, erroneously hands over 48.00 to Branch Manager
        $this->actingAs($this->cashier, 'sanctum')
            ->postJson("/api/v1/cashier/shifts/{$cs->id}/end-with-handover", [
                'total_sales' => '480.00',
                'cash_collected' => '480.00',
                'counted_cash' => '480.00',
                'handover_to_type' => 'branch_manager',
                'handover_to_id' => $this->manager->id,
                'handover_amount' => '48.00',
            ])->assertOk();

        $handover = CashierShiftHandover::where('cashier_shift_id', $cs->id)->sole();

        // Manager confirms the erroneous 48.00 receipt
        $this->actingAs($this->manager, 'sanctum')
            ->postJson("/api/v1/branch-manager/shifts/{$cs->id}/handover/approve", [
                'confirmed_amount' => '48.00',
            ])->assertOk();

        $mgrLedgerCountBefore = PersonalLedgerTransaction::where('branch_manager_id', $this->manager->id)->count();

        // AC-50 / AC-48: Original recipient (Branch Manager) initiates reversal for 48.00
        $reversalResp = $this->actingAs($this->manager, 'sanctum')
            ->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
            ->postJson("/api/v1/shifts/handovers/{$handover->id}/reversal-disputes", [
                'reason' => 'Confirmed 48.00 by mistake instead of 480.00',
            ])->assertCreated();

        $reversalId = $reversalResp->json('reversalId');
        $this->assertNotEmpty($reversalId);
        $this->assertSame('pending_sender_confirmation', $reversalResp->json('status'));

        // AC-48: Pending reversal must NOT move balances before sender confirmation
        $this->assertSame(
            $mgrLedgerCountBefore,
            PersonalLedgerTransaction::where('branch_manager_id', $this->manager->id)->count()
        );

        // AC-49 / AC-50: Original sender (Cashier) confirms reversal -> 48.00 reversed
        $confirmResp = $this->actingAs($this->cashier, 'sanctum')
            ->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
            ->postJson("/api/v1/shifts/handovers/reversals/{$reversalId}/confirm")
            ->assertOk();

        $this->assertSame('confirmed', $confirmResp->json('status'));
        $this->assertSame(4800, $confirmResp->json('reversedAmountHalalas'));

        $this->assertDatabaseHas('personal_ledger_transactions', [
            'branch_manager_id' => $this->manager->id,
            'reversal_id' => $reversalId,
            'amount' => '48.00',
            'is_cash_in' => false,
            'category' => 'handover_reversal',
        ]);
        $this->assertDatabaseHas('cashier_custody_transactions', [
            'cashier_id' => $this->cashier->id,
            'reversal_id' => $reversalId,
            'amount' => '48.00',
            'is_cash_in' => true,
            'category' => 'handover_reversal',
        ]);
    }

    public function test_ac40_ac41_cashier_debt_repayment_partial_then_full(): void
    {
        $cs = $this->createCashierShift(ShiftStatus::COMPLETED);

        // Seed 20.00 shortage debt on cashier
        CashierCustodyTransaction::create([
            'cashier_id' => $this->cashier->id,
            'related_shift_id' => $cs->id,
            'transaction_type' => 'Variance',
            'amount' => '20.00',
            'is_cash_in' => false,
            'counterpart_name' => $this->manager->name,
            'transaction_date' => now(),
            'category' => 'cash_variance',
        ]);

        // AC-40: Cashier submits 5.00 repayment
        $submit1 = $this->actingAs($this->cashier, 'sanctum')
            ->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
            ->postJson('/api/v1/shifts/repayments', [
                'managerId' => $this->manager->id,
                'amountHalalas' => 500,
                'notes' => 'Partial repayment 5 SAR',
            ])->assertCreated();

        $repayment1Id = $submit1->json('repaymentId');
        $this->assertNotEmpty($repayment1Id);
        $this->assertSame('pending_manager_confirmation', $submit1->json('status'));

        // Before confirmation, manager ledger has no repayment row
        $this->assertSame(0, PersonalLedgerTransaction::where('debt_repayment_id', $repayment1Id)->count());

        // Manager confirms 5.00 -> 15.00 (1500 halalas) remaining
        $confirm1 = $this->actingAs($this->manager, 'sanctum')
            ->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
            ->postJson("/api/v1/shifts/repayments/{$repayment1Id}/confirm")
            ->assertOk();

        $this->assertSame(500, $confirm1->json('amountHalalas'));
        $this->assertSame(1500, $confirm1->json('remainingDebtHalalas'));

        // AC-41: Cashier submits remaining 15.00 -> Manager confirms -> 0 remaining
        $submit2 = $this->actingAs($this->cashier, 'sanctum')
            ->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
            ->postJson('/api/v1/shifts/repayments', [
                'managerId' => $this->manager->id,
                'amountHalalas' => 1500,
                'notes' => 'Final repayment 15 SAR',
            ])->assertCreated();

        $repayment2Id = $submit2->json('repaymentId');
        $confirm2 = $this->actingAs($this->manager, 'sanctum')
            ->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
            ->postJson("/api/v1/shifts/repayments/{$repayment2Id}/confirm")
            ->assertOk();

        $this->assertSame(1500, $confirm2->json('amountHalalas'));
        $this->assertSame(0, $confirm2->json('remainingDebtHalalas'));
    }
}
