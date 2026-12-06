<?php

namespace Tests\Feature\Shift;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\Cashier\Models\Cashier;
use Modules\Custody\Models\CashierCustodyTransaction;
use Modules\Custody\Models\PersonalLedgerTransaction;
use Modules\Custody\Services\CashierCustodyService;
use Modules\Shift\Enums\ShiftStatus;
use Modules\Shift\Models\CashierShift;
use Modules\Shift\Models\Shift;
use Modules\Shift\Models\ShiftDebtRepayment;
use Modules\Shift\Models\ShiftReportRevision;
use Modules\Shift\Services\ShiftLiabilityLegacyPostingLinkService;
use PHPUnit\Framework\Attributes\TestWith;
use Modules\Shift\Models\ShiftLiabilityPosting;
use Tests\Support\ApprovesCashierShortages;
use Tests\TestCase;

class CashierDebtRepaymentHandoverTest extends TestCase
{
    use ApprovesCashierShortages, RefreshDatabase;

    private AsabCompany $company;
    private Branch $branch;
    private BranchManager $manager;
    private BranchManager $otherManager;
    private Cashier $cashier;
    private CashierShift $shift;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = AsabCompany::create([
            'name' => 'Repayment Co',
            'plan' => 'Professional',
            'status' => 'active',
        ]);

        $brand = AsabBrand::create([
            'company_id' => $this->company->id,
            'name' => 'Repayment Brand',
            'sub_status' => 'active',
            'status' => 'active',
        ]);

        $this->branch = Branch::factory()->create([
            'asab_brand_id' => $brand->id,
            'asab_company_id' => $this->company->id,
        ]);

        $otherBranch = Branch::factory()->create([
            'asab_brand_id' => $brand->id,
            'asab_company_id' => $this->company->id,
        ]);

        $this->manager = BranchManager::factory()->create(['branch_id' => $this->branch->id]);
        $this->otherManager = BranchManager::factory()->create(['branch_id' => $otherBranch->id]);
        $this->cashier = Cashier::factory()->create(['branch_id' => $this->branch->id, 'created_by' => $this->manager->id]);

        $shiftDef = Shift::create([
            'branch_id' => $this->branch->id,
            'name' => 'Morning',
            'start_time' => '08:00:00',
            'end_time' => '16:00:00',
        ]);

        $this->shift = CashierShift::create([
            'cashier_id' => $this->cashier->id,
            'shift_id' => $shiftDef->id,
            'branch_id' => $this->branch->id,
            'shift_date' => today(),
            'status' => 'not_started',
            'opening_balance' => '0.00',
        ]);
        $this->approveCashierShortage($this->shift, $this->cashier, $this->manager);
    }

    public function test_approved_shortage_can_be_repaid_in_two_confirmed_handovers(): void
    {
        $cashier = $this->cashier;
        $shift = $this->shift;
        $posting = ShiftLiabilityPosting::where('cashier_shift_id', $shift->id)->sole();
        $this->assertSame(2000, $posting->delta_halalas);
        $charge = CashierCustodyTransaction::findOrFail($posting->ledger_id);
        $this->assertSame('20.00', $charge->amount);
        $this->assertFalse($charge->is_cash_in);
        $this->assertSame('cash_variance', $charge->category);
        $balance = app(CashierCustodyService::class);
        $this->assertSame(-20.00, $balance->getPersonalBalanceOnly($cashier->id));
        $before = $shift->fresh()->only(['total_sales', 'cash_collected', 'card_payments', 'status']);
        $this->assertSame(ShiftStatus::COMPLETED, $before['status']);
        $revisions = ShiftReportRevision::count();

        $repayments = '/api/v1/shifts/repayments';
        $submit = fn (int $amount, BranchManager $manager, array $headers = []) => $this->actingAs($cashier, 'sanctum')
            ->postJson($repayments, ['amountHalalas' => $amount, 'managerId' => $manager->id], $headers);
        $confirm = fn (string $id, $actor) => $this->actingAs($actor, 'sanctum')
            ->postJson("{$repayments}/{$id}/confirm");

        $key = ['Idempotency-Key' => (string) Str::uuid()];
        $first = $submit(500, $this->manager, $key)->assertCreated()->json('repaymentId');
        $this->assertSame($first, $submit(500, $this->manager)->assertCreated()->json('repaymentId'));
        $this->assertSame(1, ShiftDebtRepayment::where('cashier_id', $cashier->id)->count());
        $this->assertSame(0, CashierCustodyTransaction::where('debt_repayment_id', $first)->count());
        $this->assertSame(0, PersonalLedgerTransaction::where('debt_repayment_id', $first)->count());
        $submit(501, $this->otherManager)->assertForbidden();
        $submit(1501, $this->manager)->assertUnprocessable();
        $submit(2001, $this->manager)->assertUnprocessable();
        $this->actingAs($this->manager, 'sanctum')->postJson($repayments, [
            'amountHalalas' => 500,
            'managerId' => $this->manager->id,
        ])->assertForbidden();

        $foreignCompany = AsabCompany::create(['name' => 'Other tenant', 'plan' => 'Professional', 'status' => 'active']);
        $foreignBranch = Branch::factory()->create(['asab_company_id' => $foreignCompany->id]);
        $foreignManager = BranchManager::factory()->create(['branch_id' => $foreignBranch->id]);
        $submit(500, $foreignManager)->assertForbidden();
        $confirm($first, $foreignManager)->assertForbidden();
        $confirm($first, $this->otherManager)->assertForbidden();
        $confirm($first, $cashier)->assertForbidden();
        $confirm($first, $this->manager)->assertOk()->assertJsonPath('remainingDebtHalalas', 1500);
        $confirm($first, $this->manager)->assertConflict();
        $confirm($first, $foreignManager)->assertForbidden();
        $this->assertSame($first, $submit(500, $this->manager, $key)->assertCreated()->json('repaymentId'));
        $this->assertSame(-15.00, $balance->getPersonalBalanceOnly($cashier->id));
        $submit(1501, $this->manager)->assertUnprocessable();

        $last = $submit(1500, $this->manager)->assertCreated()->json('repaymentId');
        $confirm($last, $this->manager)->assertOk()->assertJsonPath('remainingDebtHalalas', 0);
        $confirm($last, $this->manager)->assertConflict();
        $submit(1, $this->manager)->assertUnprocessable();
        $this->assertSame(0.00, $balance->getPersonalBalanceOnly($cashier->id));

        foreach ([$first => '5.00', $last => '15.00'] as $id => $amount) {
            $cashierEntry = CashierCustodyTransaction::where('debt_repayment_id', $id)->sole();
            $this->assertSame($cashier->id, $cashierEntry->cashier_id);
            $this->assertSame('debt_repayment', $cashierEntry->category);
            $this->assertSame($amount, $cashierEntry->amount);
            $this->assertTrue($cashierEntry->is_cash_in);
            $managerEntry = PersonalLedgerTransaction::where('debt_repayment_id', $id)->sole();
            $this->assertSame($this->manager->id, $managerEntry->branch_manager_id);
            $this->assertSame('debt_repayment', $managerEntry->category);
            $this->assertSame($amount, $managerEntry->amount);
            $this->assertTrue($managerEntry->is_cash_in);
        }
        $this->assertSame(2, ShiftDebtRepayment::where('cashier_id', $cashier->id)->count());
        $this->assertSame(1, ShiftLiabilityPosting::where('cashier_shift_id', $shift->id)->count());
        $this->assertSame($before, $shift->fresh()->only(['total_sales', 'cash_collected', 'card_payments', 'status']));
        $this->assertSame($revisions, ShiftReportRevision::count());
    }

    public function test_ordinary_custody_balances_do_not_create_shortage_debt(): void
    {
        $cashier = Cashier::factory()->create(['branch_id' => $this->branch->id]);
        $custody = app(CashierCustodyService::class);
        $custody->recordManualHandoverSent($cashier->id, 25, null);
        $this->assertSame(-25.00, $custody->getPersonalBalanceOnly($cashier->id));

        $payload = ['amountHalalas' => 500, 'managerId' => $this->manager->id];
        $this->actingAs($cashier, 'sanctum')->postJson('/api/v1/shifts/repayments', $payload)
            ->assertUnprocessable()
            ->assertJsonPath('errors.amountHalalas.0', 'Cashier has no outstanding debt liability to repay.');

        $custody->recordManualHandoverReceived($cashier->id, 50, null);
        $this->assertSame(25.00, $custody->getPersonalBalanceOnly($cashier->id));
        $this->postJson('/api/v1/shifts/repayments', $payload)
            ->assertUnprocessable()
            ->assertJsonPath('errors.amountHalalas.0', 'Cashier has no outstanding debt liability to repay.');
        $this->assertSame(0, ShiftDebtRepayment::where('cashier_id', $cashier->id)->count());
    }

    #[TestWith(['unlinked'], 'live unlinked shortage')]
    #[TestWith(['linked'], 'live linked shortage')]
    #[TestWith(['linked_deleted'], 'deleted linked shortage')]
    #[TestWith(['ambiguous'], 'multiple unlinked shortage candidates')]
    #[TestWith(['categorized_replacement'], 'categorized legacy replacement')]
    #[TestWith(['categorized_surplus'], 'categorized legacy surplus')]
    public function test_historical_shortage_and_cash_out_repayment_keep_their_persisted_signs(string $history): void
    {
        $cashier = Cashier::factory()->create(['branch_id' => $this->branch->id]);
        $shift = CashierShift::create([
            'cashier_id' => $cashier->id,
            'shift_id' => $this->shift->shift_id,
            'branch_id' => $this->branch->id,
            'shift_date' => today()->subDay(),
            'status' => ShiftStatus::COMPLETED,
        ]);
        $oldShortage = CashierCustodyTransaction::create([
            'cashier_id' => $cashier->id,
            'transaction_type' => 'Variance',
            'related_shift_id' => $shift->id,
            'amount' => '20.00',
            'is_cash_in' => false,
            'transaction_date' => now()->subDay(),
        ]);
        if (in_array($history, ['linked', 'linked_deleted', 'categorized_replacement'], true)) {
            app(ShiftLiabilityLegacyPostingLinkService::class)->reconcileShiftLegacyEvidence($shift);
        }
        if ($history === 'linked_deleted') {
            $oldShortage->delete();
        }
        if (in_array($history, ['unlinked', 'ambiguous', 'categorized_replacement', 'categorized_surplus'], true)) {
            $replacementCandidate = $oldShortage->replicate();
            if (in_array($history, ['categorized_replacement', 'categorized_surplus'], true)) {
                $replacementCandidate->category = 'cash_variance';
                $replacementCandidate->is_cash_in = $history === 'categorized_surplus';
            }
            $replacementCandidate->save();
            if ($history === 'unlinked') {
                $replacementCandidate->delete();
            }
        }

        $oldRepayment = CashierCustodyTransaction::create([
            'cashier_id' => $cashier->id,
            'transaction_type' => 'Debt Repayment',
            'category' => 'debt_repayment',
            'amount' => '5.00',
            'is_cash_in' => false,
            'transaction_date' => now()->subDay(),
        ]);
        $before = [$oldShortage->fresh()->getAttributes(), $oldRepayment->fresh()->getAttributes()];
        $submit = fn (int $amount) => $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/v1/shifts/repayments', ['amountHalalas' => $amount, 'managerId' => $this->manager->id]);
        if (in_array($history, ['ambiguous', 'categorized_replacement'], true)) {
            $submit(500)->assertConflict()
                ->assertJsonPath('code', 'LEGACY_LIABILITY_RECONCILIATION_REQUIRED');
            $this->assertSame(0, ShiftDebtRepayment::where('cashier_id', $cashier->id)->count());

            return;
        }
        $submit(1501)->assertUnprocessable();
        $id = $submit(1500)->assertCreated()->json('repaymentId');
        $this->actingAs($this->manager, 'sanctum')->postJson("/api/v1/shifts/repayments/{$id}/confirm")
            ->assertOk()->assertJsonPath('remainingDebtHalalas', 0);

        $this->assertSame($before, [$oldShortage->fresh()->getAttributes(), $oldRepayment->fresh()->getAttributes()]);
        $this->assertTrue(CashierCustodyTransaction::where('debt_repayment_id', $id)->sole()->is_cash_in);
    }

    public function test_cash_out_before_the_first_approved_shortage_does_not_repay_future_debt(): void
    {
        $historicPayment = CashierCustodyTransaction::create([
            'cashier_id' => $this->cashier->id,
            'transaction_type' => 'Debt Repayment',
            'category' => 'debt_repayment',
            'amount' => '20.00',
            'is_cash_in' => false,
            'transaction_date' => now()->subDay(),
        ]);
        $historicalAttributes = $historicPayment->fresh()->getAttributes();

        $id = $this->actingAs($this->cashier, 'sanctum')->postJson('/api/v1/shifts/repayments', [
            'amountHalalas' => 2000,
            'managerId' => $this->manager->id,
        ])->assertCreated()->json('repaymentId');

        $this->actingAs($this->manager, 'sanctum')->postJson("/api/v1/shifts/repayments/{$id}/confirm")
            ->assertOk()->assertJsonPath('remainingDebtHalalas', 0);
        $this->assertSame($historicalAttributes, $historicPayment->fresh()->getAttributes());
    }

    private function cashierDebtBalance(): float
    {
        $in = (float) CashierCustodyTransaction::where('cashier_id', $this->cashier->id)->where('is_cash_in', true)->sum('amount');
        $out = (float) CashierCustodyTransaction::where('cashier_id', $this->cashier->id)->where('is_cash_in', false)->sum('amount');

        return round($out - $in, 2);
    }

    public function test_cashier_submits_debt_repayment_handover_status_pending(): void
    {
        $this->assertEquals(20.00, $this->cashierDebtBalance());

        $response = $this->actingAs($this->cashier, 'sanctum')
            ->postJson('/api/v1/shifts/repayments', [
                'amountHalalas' => 500, // 5.00 SAR
                'managerId' => $this->manager->id,
                'notes' => 'Partial shortage repayment for Shift #89',
            ]);

        $response->assertStatus(201);
        $response->assertJson([
            'success' => true,
            'status' => 'pending_manager_confirmation',
        ]);

        $repayment = ShiftDebtRepayment::where('cashier_id', $this->cashier->id)->first();
        $this->assertNotNull($repayment);
        $this->assertEquals('pending_manager_confirmation', $repayment->status);
        $this->assertEquals(500, $repayment->amount_halalas);

        // Before manager confirmation, debt balance is UNTOUCHED (zero balance movement)
        $this->assertEquals(20.00, $this->cashierDebtBalance());
    }

    public function test_cannot_submit_debt_repayment_when_cashier_has_zero_debt(): void
    {
        $repayment = $this->actingAs($this->cashier, 'sanctum')->postJson('/api/v1/shifts/repayments', [
            'amountHalalas' => 2000,
            'managerId' => $this->manager->id,
        ])->assertCreated()->json('repaymentId');
        $this->actingAs($this->manager, 'sanctum')->postJson("/api/v1/shifts/repayments/{$repayment}/confirm")->assertOk();
        $this->assertEquals(0.00, $this->cashierDebtBalance());

        $response = $this->actingAs($this->cashier, 'sanctum')
            ->postJson('/api/v1/shifts/repayments', [
                'amountHalalas' => 500,
                'managerId' => $this->manager->id,
            ]);

        $response->assertStatus(422);
    }

    public function test_cannot_submit_debt_repayment_exceeding_outstanding_debt(): void
    {
        $this->assertEquals(20.00, $this->cashierDebtBalance());

        // Attempt to repay 25.00 SAR (2500 halalas) when debt is 20.00 SAR (2000 halalas)
        $response = $this->actingAs($this->cashier, 'sanctum')
            ->postJson('/api/v1/shifts/repayments', [
                'amountHalalas' => 2500,
                'managerId' => $this->manager->id,
            ]);

        $response->assertStatus(422);
    }

    public function test_submission_replay_returns_existing_pending_repayment(): void
    {
        $this->actingAs($this->cashier, 'sanctum')
            ->postJson('/api/v1/shifts/repayments', [
                'amountHalalas' => 500,
                'managerId' => $this->manager->id,
            ])
            ->assertStatus(201);

        $countBefore = ShiftDebtRepayment::count();
        $this->assertEquals(1, $countBefore);

        // Replay same submission
        $response = $this->actingAs($this->cashier, 'sanctum')
            ->postJson('/api/v1/shifts/repayments', [
                'amountHalalas' => 500,
                'managerId' => $this->manager->id,
            ]);

        $response->assertStatus(201);
        $this->assertEquals($countBefore, ShiftDebtRepayment::count());
    }

    public function test_non_assigned_manager_cannot_confirm_repayment(): void
    {
        $repayment = ShiftDebtRepayment::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'cashier_id' => $this->cashier->id,
            'manager_id' => $this->manager->id,
            'amount_halalas' => 500,
            'status' => 'pending_manager_confirmation',
        ]);

        $response = $this->actingAs($this->otherManager, 'sanctum')
            ->postJson("/api/v1/shifts/repayments/{$repayment->id}/confirm");

        $response->assertStatus(403);
    }

    public function test_manager_confirms_partial_debt_repayment_reduces_debt_without_sales_or_report_reopen(): void
    {
        $revisionsCountBefore = ShiftReportRevision::count();
        $salesBefore = $this->shift->fresh()->only(['total_sales', 'cash_collected', 'card_payments', 'status']);

        $repayment = ShiftDebtRepayment::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'cashier_id' => $this->cashier->id,
            'manager_id' => $this->manager->id,
            'amount_halalas' => 500, // 5.00 SAR repayment
            'status' => 'pending_manager_confirmation',
        ]);

        $response = $this->actingAs($this->manager, 'sanctum')
            ->postJson("/api/v1/shifts/repayments/{$repayment->id}/confirm");

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'status' => 'confirmed',
            'amountHalalas' => 500,
            'remainingDebtHalalas' => 1500, // 15.00 SAR remaining (AC-40)
        ]);

        $repayment->refresh();
        $this->assertEquals('confirmed', $repayment->status);
        $this->assertEquals($this->manager->id, $repayment->confirmed_by_id);
        $this->assertNotNull($repayment->confirmed_at);

        // Cashier debt is reduced by 5.00 SAR -> 15.00 SAR remains
        $this->assertEquals(15.00, $this->cashierDebtBalance());

        // E07: Verify debt_repayment_id linkage in cashier custody transaction
        $cashierTx = CashierCustodyTransaction::where('cashier_id', $this->cashier->id)
            ->where('category', 'debt_repayment')
            ->first();
        $this->assertNotNull($cashierTx);
        $this->assertEquals($repayment->id, $cashierTx->debt_repayment_id);
        $this->assertTrue((bool) $cashierTx->is_cash_in);
        $this->assertEquals('5.00', (string) $cashierTx->amount);

        // E07: Verify debt_repayment_id linkage in manager personal ledger
        $managerTx = PersonalLedgerTransaction::where('branch_manager_id', $this->manager->id)
            ->where('category', 'debt_repayment')
            ->first();
        $this->assertNotNull($managerTx);
        $this->assertEquals($repayment->id, $managerTx->debt_repayment_id);
        $this->assertTrue((bool) $managerTx->is_cash_in);
        $this->assertEquals('5.00', (string) $managerTx->amount);

        // Report was NOT reopened and no new sales created (COR-09)
        $this->assertEquals($revisionsCountBefore, ShiftReportRevision::count());
        $this->assertEquals($salesBefore, $this->shift->fresh()->only(['total_sales', 'cash_collected', 'card_payments', 'status']));
    }

    public function test_manager_confirms_sequential_partial_repayments_down_to_zero(): void
    {
        // Repayment 1: 5.00 SAR
        $rep1 = ShiftDebtRepayment::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'cashier_id' => $this->cashier->id,
            'manager_id' => $this->manager->id,
            'amount_halalas' => 500,
            'status' => 'pending_manager_confirmation',
        ]);

        $this->actingAs($this->manager, 'sanctum')
            ->postJson("/api/v1/shifts/repayments/{$rep1->id}/confirm")
            ->assertStatus(200)
            ->assertJson([
                'remainingDebtHalalas' => 1500,
            ]);
        $this->assertEquals(15.00, $this->cashierDebtBalance());

        // Repayment 2: 15.00 SAR
        $rep2 = ShiftDebtRepayment::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'cashier_id' => $this->cashier->id,
            'manager_id' => $this->manager->id,
            'amount_halalas' => 1500,
            'status' => 'pending_manager_confirmation',
        ]);

        $this->actingAs($this->manager, 'sanctum')
            ->postJson("/api/v1/shifts/repayments/{$rep2->id}/confirm")
            ->assertStatus(200)
            ->assertJson([
                'remainingDebtHalalas' => 0,
            ]);
        $this->assertEquals(0.00, $this->cashierDebtBalance());
    }

    public function test_manager_confirms_complete_debt_repayment_reaches_zero(): void
    {
        $repayment = ShiftDebtRepayment::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'cashier_id' => $this->cashier->id,
            'manager_id' => $this->manager->id,
            'amount_halalas' => 2000, // 20.00 SAR complete repayment (AC-41)
            'status' => 'pending_manager_confirmation',
        ]);

        $response = $this->actingAs($this->manager, 'sanctum')
            ->postJson("/api/v1/shifts/repayments/{$repayment->id}/confirm");

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'status' => 'confirmed',
            'amountHalalas' => 2000,
            'remainingDebtHalalas' => 0,
        ]);

        // Cashier debt is now 0.00 SAR
        $this->assertEquals(0.00, $this->cashierDebtBalance());
    }

    public function test_cannot_confirm_already_confirmed_repayment(): void
    {
        $repayment = ShiftDebtRepayment::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'cashier_id' => $this->cashier->id,
            'manager_id' => $this->manager->id,
            'amount_halalas' => 500,
            'status' => 'confirmed',
            'confirmed_at' => now(),
            'confirmed_by_id' => $this->manager->id,
        ]);

        $response = $this->actingAs($this->manager, 'sanctum')
            ->postJson("/api/v1/shifts/repayments/{$repayment->id}/confirm");

        $response->assertStatus(409);
    }
}
