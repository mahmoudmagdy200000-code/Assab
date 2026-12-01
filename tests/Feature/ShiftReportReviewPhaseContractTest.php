<?php

namespace Tests\Feature;

require_once __DIR__.'/Pkg6ApprovalStageGuardTest.php';

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Operation;
use Modules\Admin\Models\Shift as AdminShift;
use Modules\Admin\Support\OperationEnums;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\Cashier\Models\Cashier;
use Modules\Shift\Events\DailyReportSubmittedEvent;
use Modules\Shift\Models\CashierShift;
use Modules\Shift\Services\ShiftCashCountService;
use Modules\Shift\Services\ShiftReportRevisionService;
use Modules\Shift\Services\ShiftReportReviewService;
use Tests\TestCase;

class ShiftReportReviewPhaseContractTest extends TestCase
{
    use RefreshDatabase;
    use Pkg6ReviewFixture {
        Pkg6ReviewFixture::setUp as pkg6SetUp;
    }

    protected function setUp(): void
    {
        $this->pkg6SetUp();

        CompanyUser::create([
            'company_id' => $this->accountant->company_id,
            'user_id' => $this->accountant->id,
            'role_key' => 'accountant',
            'status' => 'active',
        ]);
        CompanyUser::create([
            'company_id' => $this->head->company_id,
            'user_id' => $this->head->id,
            'role_key' => 'head',
            'status' => 'active',
        ]);
    }

    private function createUnlinkedPendingShift(): Operation
    {
        $cashier = Cashier::factory()->create(['branch_id' => $this->operation->branch_id]);
        $source = CashierShift::withoutEvents(fn () => CashierShift::factory()->completed()->create([
            'cashier_id' => $cashier->id,
            'shift_id' => $this->source->shift_id,
            'shift_date' => today(),
            'total_sales' => '50.00',
            'card_payments' => '0.00',
            'cash_collected' => '50.00',
        ]));
        $admin = AdminShift::create([
            'company_id' => $this->operation->company_id,
            'branch_id' => $this->operation->branch_id,
            'legacy_shift_id' => $source->id,
            'cashier_name' => 'Unlinked Cashier',
            'shift_type' => 'test',
            'status' => 'pending_review',
            'sales_amount' => 5000,
            'cash_count_state' => 'counted',
            'cash_actual' => 5000,
            'cash_expected' => 5000,
            'variance' => 0,
        ]);

        return Operation::create([
            'public_id' => 'SHF-'.strtoupper(Str::random(10)),
            'company_id' => $this->operation->company_id,
            'branch_id' => $this->operation->branch_id,
            'module_key' => 'shifts',
            'origin' => 'mobile',
            'status' => 'pending',
            'payload' => [
                'shiftId' => $admin->id,
                'legacyShiftId' => $source->id,
                'salesHalalas' => 5000,
                'cardTotalHalalas' => 0,
                'aggregatorTotalsHalalas' => 0,
                'cashActualHalalas' => 5000,
                'cashExpectedHalalas' => 5000,
                'varianceHalalas' => 0,
            ],
            'operation_date' => now(),
        ]);
    }

    public function test_member_shift_report_review_phase_transitions_through_list_and_detail_from_day_close_to_head_review(): void
    {
        // Reset day to unsubmitted state and fire bridge once to confirm pre-day-close stays fail-closed (null).
        DB::table('branch_manager_shifts')->where('id', $this->day->id)->update([
            'daily_report_submitted' => false,
            'daily_report_submitted_at' => null,
        ]);
        $this->day->refresh();

        $unlinked = $this->createUnlinkedPendingShift();
        $listUrl = "/api/v1/operations?moduleKey=shifts&branchId={$this->operation->branch_id}";
        $detailUrl = "/api/v1/operations/{$this->operation->id}";

        $this->actingAs($this->accountant, 'sanctum');
        $beforeList = collect($this->getJson($listUrl)->assertOk()->json('data'));
        $this->assertNull($beforeList->firstWhere('id', $this->operation->id)['reportReview']);
        $this->getJson($detailUrl)->assertOk()->assertJsonPath('reportReview', null);

        // Manager submits daily close report -> DailyReportSubmittedEvent -> BridgeManagerDailyClose.
        $dayRev = app(ShiftReportRevisionService::class)->recordManagerRevision(
            $this->day,
            'branch_manager',
            $this->day->branch_manager_id,
        );
        DB::table('branch_manager_shifts')->where('id', $this->day->id)->update([
            'daily_report_submitted' => true,
            'daily_report_submitted_at' => now(),
        ]);
        $this->day->refresh();

        event(new DailyReportSubmittedEvent($this->day));

        // List and detail must both expose reportReview.phase = 'accountant_review' for the member shift.
        $afterCloseList = collect($this->getJson($listUrl)->assertOk()->json('data'));
        $memberRow = $afterCloseList->firstWhere('id', $this->operation->id);
        $this->assertSame('pending', $memberRow['status']);
        $this->assertSame('accountant_review', $memberRow['reportReview']['phase'] ?? null);
        $this->assertSame($this->day->id, $memberRow['reportReview']['day_id'] ?? null);
        $this->assertSame($dayRev->id, $memberRow['reportReview']['submitted_day_revision_id'] ?? null);

        $this->getJson($detailUrl)->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('reportReview.phase', 'accountant_review')
            ->assertJsonPath('reportReview.day_id', $this->day->id)
            ->assertJsonPath('reportReview.submitted_day_revision_id', $dayRev->id);

        // Non-member / unlinked shift on the same branch remains fail-closed (null reportReview).
        $unlinkedRow = $afterCloseList->firstWhere('id', $unlinked->id);
        $this->assertNull($unlinkedRow['reportReview']);
        $this->getJson("/api/v1/operations/{$unlinked->id}")->assertOk()->assertJsonPath('reportReview', null);

        // Accountant approves SHF through HTTP -> transitions to approved / head_review in all projections.
        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/operations/{$this->operation->id}/approve")
            ->assertOk()
            ->assertJsonPath('status', 'approved')
            ->assertJsonPath('reportReview.phase', 'head_review');

        $afterApproveList = collect($this->getJson($listUrl)->assertOk()->json('data'));
        $approvedRow = $afterApproveList->firstWhere('id', $this->operation->id);
        $this->assertSame('approved', $approvedRow['status']);
        $this->assertSame('head_review', $approvedRow['reportReview']['phase'] ?? null);

        $this->getJson($detailUrl)->assertOk()
            ->assertJsonPath('status', 'approved')
            ->assertJsonPath('reportReview.phase', 'head_review');

        $this->actingAs($this->head, 'sanctum');
        $headRow = collect($this->getJson('/api/v1/head/operations/pending?moduleKey=shifts')->assertOk()->json('data'))
            ->firstWhere('id', $this->operation->id);
        $this->assertNotNull($headRow);
        $this->assertSame('approved', $headRow['status']);
        $this->assertSame('head_review', $headRow['reportReview']['phase'] ?? null);

        // Re-dispatching DailyReportSubmittedEvent is idempotent and must not overwrite head_review or duplicate SAL.
        event(new DailyReportSubmittedEvent($this->day->fresh()));
        $this->assertSame('approved', $this->operation->fresh()->status);
        $this->assertSame('head_review', $this->operation->fresh()->payload['pkg6Review']['phase'] ?? null);
        $this->assertSame(1, Operation::where('module_key', 'sales')->where('payload->managerShiftId', $this->day->id)->count());
    }

    public function test_unknown_phase_and_ineligible_roles_cannot_approve_shift_operation(): void
    {
        // Unknown explicit phase is refused (409) and leaves status pending.
        $payload = $this->operation->payload;
        $payload['pkg6Review'] = ['phase' => 'unknown_stage', 'day_id' => $this->day->id];
        $this->operation->update(['payload' => $payload]);

        $this->actingAs($this->accountant, 'sanctum')
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/operations/{$this->operation->id}/approve")
            ->assertStatus(409);
        $this->assertSame('pending', $this->operation->fresh()->status);
        $this->assertSame('unknown_stage', $this->operation->fresh()->payload['pkg6Review']['phase'] ?? null);

        // Restore valid accountant_review phase and test ineligible roles.
        $payload['pkg6Review'] = ['phase' => 'accountant_review', 'day_id' => $this->day->id];
        $this->operation->update(['payload' => $payload]);

        $procurement = AsabUser::create([
            'company_id' => $this->accountant->company_id,
            'name' => 'Procurement User',
            'email' => 'pkg6-proc@test.invalid',
            'password' => 'test',
            'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $procurement->id, 'role_key' => 'procurement', 'scope' => 'all']);
        CompanyUser::create([
            'company_id' => $this->accountant->company_id,
            'user_id' => $procurement->id,
            'role_key' => 'procurement',
            'status' => 'active',
        ]);

        $foreignCompany = AsabCompany::create(['name' => 'Other Co', 'plan' => 'Professional', 'status' => 'active']);
        Branch::factory()->create(['asab_company_id' => $foreignCompany->id]);
        $foreignAccountant = AsabUser::create([
            'company_id' => $foreignCompany->id,
            'name' => 'Foreign Accountant',
            'email' => 'pkg6-foreign@test.invalid',
            'password' => 'test',
            'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $foreignAccountant->id, 'role_key' => 'accountant', 'scope' => 'all']);
        CompanyUser::create([
            'company_id' => $foreignCompany->id,
            'user_id' => $foreignAccountant->id,
            'role_key' => 'accountant',
            'status' => 'active',
        ]);

        foreach ([$this->head, $procurement, $foreignAccountant] as $actor) {
            $statusCode = $actor->is($foreignAccountant) ? 404 : 403;
            $response = $this->actingAs($actor, 'sanctum')
                ->withHeader('Idempotency-Key', (string) Str::uuid())
                ->postJson("/api/v1/operations/{$this->operation->id}/approve");
            $this->assertTrue(in_array($response->status(), [$statusCode, 403, 404], true));
            $this->assertSame('pending', $this->operation->fresh()->status);
        }
    }

    public function test_already_submitted_workday_with_null_report_review_exposes_accountant_review_in_list_and_detail_and_allows_approval(): void
    {
        // Pkg6ReviewFixture starts with an already-submitted day (daily_report_submitted = true)
        // and active daily lock membership, while $this->operation->payload has NO pkg6Review key
        // (matching the Staging state when the day was submitted before the bridge fix).
        $this->assertArrayNotHasKey('pkg6Review', $this->operation->payload ?? []);

        $dayRev = app(ShiftReportRevisionService::class)->recordManagerRevision(
            $this->day,
            'branch_manager',
            $this->day->branch_manager_id,
        );
        $unlinked = $this->createUnlinkedPendingShift();

        $listUrl = "/api/v1/operations?moduleKey=shifts&branchId={$this->operation->branch_id}";
        $accountantListUrl = "/api/v1/accountant/operations?moduleKey=shifts&branchId={$this->operation->branch_id}";
        $detailUrl = "/api/v1/operations/{$this->operation->id}";

        $this->actingAs($this->accountant, 'sanctum');

        $listRow = collect($this->getJson($listUrl)->assertOk()->json('data'))->firstWhere('id', $this->operation->id);
        $this->assertSame('pending', $listRow['status']);
        $this->assertSame('accountant_review', $listRow['reportReview']['phase'] ?? null);
        $this->assertSame($this->day->id, $listRow['reportReview']['day_id'] ?? null);
        $this->assertSame($dayRev->id, $listRow['reportReview']['submitted_day_revision_id'] ?? null);

        $accountantRow = collect($this->getJson($accountantListUrl)->assertOk()->json('data'))->firstWhere('id', $this->operation->id);
        $this->assertSame('accountant_review', $accountantRow['reportReview']['phase'] ?? null);
        $this->assertSame($this->day->id, $accountantRow['reportReview']['day_id'] ?? null);

        $this->getJson($detailUrl)->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('reportReview.phase', 'accountant_review')
            ->assertJsonPath('reportReview.day_id', $this->day->id)
            ->assertJsonPath('reportReview.submitted_day_revision_id', $dayRev->id);

        // Read endpoints remain strictly read-only on raw stored payload.
        $this->assertArrayNotHasKey('pkg6Review', $this->operation->fresh()->payload ?? []);

        // Unlinked pending shift stays fail-closed (null).
        $unlinkedRow = collect($this->getJson($listUrl)->assertOk()->json('data'))->firstWhere('id', $unlinked->id);
        $this->assertNull($unlinkedRow['reportReview']);
        $this->getJson("/api/v1/operations/{$unlinked->id}")->assertOk()->assertJsonPath('reportReview', null);

        // If fresh_count_required becomes true or membership revision goes stale, projection fails closed to null.
        DB::table('shift_report_aggregates')->where('source_type', 'cashier_shift')->where('source_id', $this->source->id)
            ->update(['fresh_count_required' => true]);
        $this->getJson($detailUrl)->assertOk()->assertJsonPath('reportReview', null);
        $staleRow = collect($this->getJson($listUrl)->assertOk()->json('data'))->firstWhere('id', $this->operation->id);
        $this->assertNull($staleRow['reportReview']);

        DB::table('shift_report_aggregates')->where('source_type', 'cashier_shift')->where('source_id', $this->source->id)
            ->update(['fresh_count_required' => false]);

        // Accountant can approve through HTTP once the already-submitted shift is eligible.
        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/operations/{$this->operation->id}/approve")
            ->assertOk()
            ->assertJsonPath('status', 'approved')
            ->assertJsonPath('reportReview.phase', 'head_review');

        $approvedListRow = collect($this->getJson($listUrl)->assertOk()->json('data'))->firstWhere('id', $this->operation->id);
        $this->assertSame('approved', $approvedListRow['status']);
        $this->assertSame('head_review', $approvedListRow['reportReview']['phase'] ?? null);

        $this->getJson($detailUrl)->assertOk()
            ->assertJsonPath('status', 'approved')
            ->assertJsonPath('reportReview.phase', 'head_review');

        $this->actingAs($this->head, 'sanctum');
        $headRow = collect($this->getJson('/api/v1/head/operations/pending?moduleKey=shifts')->assertOk()->json('data'))
            ->firstWhere('id', $this->operation->id);
        $this->assertNotNull($headRow);
        $this->assertSame('approved', $headRow['status']);
        $this->assertSame('head_review', $headRow['reportReview']['phase'] ?? null);
    }

    public function test_existing_returned_and_final_states_are_preserved_in_list_and_detail(): void
    {
        $listUrl = "/api/v1/operations?moduleKey=shifts&branchId={$this->operation->branch_id}";
        $detailUrl = "/api/v1/operations/{$this->operation->id}";

        // 1. Preserve head_returned phase + cycle and continue refusing accountant approve (409).
        $headReturnCycle = (string) Str::uuid();
        $payload = $this->operation->payload;
        $payload['pkg6Review'] = [
            'phase' => 'head_returned',
            'return_cycle' => $headReturnCycle,
            'original_day_id' => $this->day->id,
            'return_reason' => 'Recheck shift cash count',
        ];
        $this->operation->update(['status' => 'pending', 'payload' => $payload]);

        $this->actingAs($this->accountant, 'sanctum');
        $headReturnedRow = collect($this->getJson($listUrl)->assertOk()->json('data'))->firstWhere('id', $this->operation->id);
        $this->assertSame('pending', $headReturnedRow['status']);
        $this->assertSame('head_returned', $headReturnedRow['reportReview']['phase'] ?? null);
        $this->assertSame($headReturnCycle, $headReturnedRow['reportReview']['return_cycle'] ?? null);

        $this->getJson($detailUrl)->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('reportReview.phase', 'head_returned')
            ->assertJsonPath('reportReview.return_cycle', $headReturnCycle);

        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/operations/{$this->operation->id}/approve")
            ->assertStatus(409);

        // 2. Preserve manager_returned state (rejected + return_cycle).
        $mgrReturnCycle = (string) Str::uuid();
        $payload['pkg6Review'] = [
            'phase' => 'manager_returned',
            'return_cycle' => $mgrReturnCycle,
            'original_day_id' => $this->day->id,
            'return_reason' => 'Fix count',
        ];
        $this->operation->update(['status' => 'rejected', 'payload' => $payload]);

        $mgrReturnedRow = collect($this->getJson($listUrl)->assertOk()->json('data'))->firstWhere('id', $this->operation->id);
        $this->assertSame('rejected', $mgrReturnedRow['status']);
        $this->assertSame('manager_returned', $mgrReturnedRow['reportReview']['phase'] ?? null);
        $this->assertSame($mgrReturnCycle, $mgrReturnedRow['reportReview']['return_cycle'] ?? null);

        $this->getJson($detailUrl)->assertOk()
            ->assertJsonPath('status', 'rejected')
            ->assertJsonPath('reportReview.phase', 'manager_returned')
            ->assertJsonPath('reportReview.return_cycle', $mgrReturnCycle);

        // 3. Preserve final-approved with null pkg6Review AND final-approved with explicit pkg6Review.
        unset($payload['pkg6Review']);
        $this->operation->update(['status' => 'final-approved', 'payload' => $payload]);

        $finalNullRow = collect($this->getJson($listUrl)->assertOk()->json('data'))->firstWhere('id', $this->operation->id);
        $this->assertSame('final-approved', $finalNullRow['status']);
        $this->assertNull($finalNullRow['reportReview']);
        $this->getJson($detailUrl)->assertOk()
            ->assertJsonPath('status', 'final-approved')
            ->assertJsonPath('reportReview', null);

        $payload['pkg6Review'] = ['phase' => 'head_review', 'day_id' => $this->day->id];
        $this->operation->update(['payload' => $payload]);

        $this->actingAs($this->head, 'sanctum');
        $headFinalRow = collect($this->getJson('/api/v1/head/operations/final-approved?moduleKey=shifts')->assertOk()->json('data'))
            ->firstWhere('id', $this->operation->id);
        $this->assertNotNull($headFinalRow);
        $this->assertSame('final-approved', $headFinalRow['status']);
        $this->assertSame('head_review', $headFinalRow['reportReview']['phase'] ?? null);
        $this->getJson($detailUrl)->assertOk()
            ->assertJsonPath('status', 'final-approved')
            ->assertJsonPath('reportReview.phase', 'head_review');
    }

    public function test_recount_required_blocks_initializing_and_presenting_stored_accountant_review_while_preserving_return_and_final_flows(): void
    {
        $listUrl = "/api/v1/operations?moduleKey=shifts&branchId={$this->operation->branch_id}";
        $accountantListUrl = "/api/v1/accountant/operations?moduleKey=shifts&branchId={$this->operation->branch_id}";
        $detailUrl = "/api/v1/operations/{$this->operation->id}";

        // 1. Initialization guard: when fresh_count_required is true at day submit, bridge does not stamp accountant_review.
        DB::table('branch_manager_shifts')->where('id', $this->day->id)->update([
            'daily_report_submitted' => false,
            'daily_report_submitted_at' => null,
        ]);
        DB::table('shift_report_aggregates')
            ->where('source_type', 'cashier_shift')
            ->where('source_id', $this->source->id)
            ->update(['fresh_count_required' => true]);

        $dayRev = app(ShiftReportRevisionService::class)->recordManagerRevision(
            $this->day->fresh(),
            'branch_manager',
            $this->day->branch_manager_id,
        );
        DB::table('branch_manager_shifts')->where('id', $this->day->id)->update([
            'daily_report_submitted' => true,
            'daily_report_submitted_at' => now(),
        ]);
        $this->day->refresh();

        event(new DailyReportSubmittedEvent($this->day));

        $this->assertNull($this->operation->fresh()->payload['pkg6Review'] ?? null);

        $this->actingAs($this->accountant, 'sanctum');
        $this->assertNull(collect($this->getJson($listUrl)->assertOk()->json('data'))->firstWhere('id', $this->operation->id)['reportReview']);
        $this->assertNull(collect($this->getJson($accountantListUrl)->assertOk()->json('data'))->firstWhere('id', $this->operation->id)['reportReview']);
        $this->getJson($detailUrl)->assertOk()->assertJsonPath('reportReview', null);
        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/operations/{$this->operation->id}/approve")
            ->assertStatus(409);

        // 2. Restore readiness and re-dispatch bridge -> stored phase becomes 'accountant_review'.
        DB::table('shift_report_aggregates')
            ->where('source_type', 'cashier_shift')
            ->where('source_id', $this->source->id)
            ->update(['fresh_count_required' => false]);

        event(new DailyReportSubmittedEvent($this->day->fresh()));

        $this->assertSame('accountant_review', $this->operation->fresh()->payload['pkg6Review']['phase'] ?? null);
        $readyRow = collect($this->getJson($listUrl)->assertOk()->json('data'))->firstWhere('id', $this->operation->id);
        $this->assertSame('accountant_review', $readyRow['reportReview']['phase'] ?? null);
        $this->getJson($detailUrl)->assertOk()
            ->assertJsonPath('reportReview.phase', 'accountant_review')
            ->assertJsonPath('reportReview.submitted_day_revision_id', $dayRev->id)
            ->assertJsonPath('payload.pkg6Review.phase', 'accountant_review');

        // 3. Require a recount AFTER accountant_review has been stored -> list and detail both disable approval.
        $rev2 = app(ShiftReportRevisionService::class)->recordCashierRevision($this->source, 'cashier', $this->source->cashier_id);
        DB::table('shift_report_aggregates')
            ->where('source_type', 'cashier_shift')
            ->where('source_id', $this->source->id)
            ->update(['fresh_count_required' => true]);

        // Raw stored payload keeps historical marker, but every presentation surface fails closed with phase = null.
        $this->assertSame('accountant_review', $this->operation->fresh()->payload['pkg6Review']['phase'] ?? null);

        $staleListRow = collect($this->getJson($listUrl)->assertOk()->json('data'))->firstWhere('id', $this->operation->id);
        $this->assertSame('pending', $staleListRow['status']);
        $this->assertNull($staleListRow['reportReview']['phase']);

        $staleAccRow = collect($this->getJson($accountantListUrl)->assertOk()->json('data'))->firstWhere('id', $this->operation->id);
        $this->assertSame('pending', $staleAccRow['status']);
        $this->assertNull($staleAccRow['reportReview']['phase']);

        $this->getJson($detailUrl)->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('reportReview.phase', null)
            ->assertJsonPath('payload.pkg6Review.phase', null);

        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/operations/{$this->operation->id}/approve")
            ->assertStatus(409);
        $this->assertSame('pending', $this->operation->fresh()->status);

        // 4. Record the fresh recount and preserve return + final approval flows end-to-end.
        $recount = DB::transaction(fn () => app(ShiftCashCountService::class)->record(
            $this->source->fresh(),
            $rev2,
            10000,
            0,
            0,
            10000,
        ));
        $this->membership->update(['report_revision' => $recount->evidence_revision_id]);

        $recountedRow = collect($this->getJson($listUrl)->assertOk()->json('data'))->firstWhere('id', $this->operation->id);
        $this->assertSame('accountant_review', $recountedRow['reportReview']['phase'] ?? null);
        $this->getJson($detailUrl)->assertOk()
            ->assertJsonPath('reportReview.phase', 'accountant_review')
            ->assertJsonPath('payload.pkg6Review.phase', 'accountant_review');

        // Accountant approve -> approved / head_review.
        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/operations/{$this->operation->id}/approve")
            ->assertOk()
            ->assertJsonPath('status', 'approved')
            ->assertJsonPath('reportReview.phase', 'head_review');

        // Head return -> pending / head_returned preserved in list & detail.
        $reasonKey = (string) array_key_first(OperationEnums::rejectionReasons('shifts'));
        $this->actingAs($this->head, 'sanctum')
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/operations/{$this->operation->id}/reject", [
                'reason' => $reasonKey,
                'notes' => 'Verify recounted slip',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('reportReview.phase', 'head_returned');

        $headReturnedRow = collect($this->actingAs($this->accountant, 'sanctum')->getJson($listUrl)->assertOk()->json('data'))
            ->firstWhere('id', $this->operation->id);
        $this->assertSame('head_returned', $headReturnedRow['reportReview']['phase'] ?? null);
        $this->getJson($detailUrl)->assertOk()->assertJsonPath('reportReview.phase', 'head_returned');

        // Accountant return to manager -> rejected / manager_returned preserved in list & detail.
        $returnedToMgr = $this->actingAs($this->accountant, 'sanctum')
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/operations/{$this->operation->id}/reject", [
                'reason' => $reasonKey,
                'notes' => 'Manager verify recounted cash',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'rejected')
            ->assertJsonPath('reportReview.phase', 'manager_returned');

        $returnCycle = (string) $returnedToMgr->json('reportReview.return_cycle');
        $this->assertNotSame('', $returnCycle);
        $mgrReturnedRow = collect($this->getJson($listUrl)->assertOk()->json('data'))->firstWhere('id', $this->operation->id);
        $this->assertSame('manager_returned', $mgrReturnedRow['reportReview']['phase'] ?? null);
        $this->getJson($detailUrl)->assertOk()->assertJsonPath('reportReview.phase', 'manager_returned');

        // Manager resubmits -> pending / accountant_review -> Accountant approve -> Head final approve.
        $manager = BranchManager::findOrFail($this->day->branch_manager_id);
        app(ShiftReportReviewService::class)->resubmit(
            $this->source->fresh(),
            $manager,
            $rev2->revision_number,
            null,
            $returnCycle,
            'Verified recounted cash',
            (string) Str::uuid(),
        );

        $this->actingAs($this->accountant, 'sanctum')
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/operations/{$this->operation->id}/approve")
            ->assertOk()
            ->assertJsonPath('status', 'approved')
            ->assertJsonPath('reportReview.phase', 'head_review');

        $this->actingAs($this->head, 'sanctum')
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/operations/{$this->operation->id}/final-approve")
            ->assertOk()
            ->assertJsonPath('status', 'final-approved')
            ->assertJsonPath('reportReview.phase', 'head_review');

        $finalListRow = collect($this->getJson('/api/v1/head/operations/final-approved?moduleKey=shifts')->assertOk()->json('data'))
            ->firstWhere('id', $this->operation->id);
        $this->assertNotNull($finalListRow);
        $this->assertSame('final-approved', $finalListRow['status']);
        $this->assertSame('head_review', $finalListRow['reportReview']['phase'] ?? null);
        $this->getJson($detailUrl)->assertOk()
            ->assertJsonPath('status', 'final-approved')
            ->assertJsonPath('reportReview.phase', 'head_review');
    }
}
