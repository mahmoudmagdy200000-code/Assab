<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Employee;
use Modules\Admin\Models\EmployeeMovement;
use Modules\Admin\Models\EmployeeSettlementRequest;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\Cashier\Models\Cashier;
use Modules\Custody\Models\CashierCustodyTransaction;
use Modules\Custody\Models\PersonalLedgerTransaction;
use Modules\Shift\Enums\HandoverStatus;
use Modules\Shift\Enums\ShiftStatus;
use Modules\Shift\Models\BranchManagerShift;
use Modules\Shift\Models\CashierShift;
use Modules\Shift\Models\CashierShiftHandover;
use Modules\Shift\Models\CashierShiftHandoverReceipt;
use Modules\Shift\Models\Shift;
use Modules\Shift\Models\ShiftHandoverStatus;
use Modules\Shift\Services\HandoverService;
use Modules\Shift\Services\ShiftCashCountService;
use Modules\Shift\Services\ShiftReportRevisionService;
use Tests\TestCase;

class Wave5EmployeesSettlementsTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $company;

    private AsabBrand $brand;

    private Branch $branch;

    private AsabUser $companyAdmin;

    private AsabUser $accountant;

    private AsabUser $head;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = AsabCompany::create([
            'name' => 'Wave5 Day9 Co',
            'plan' => 'Professional',
            'status' => 'active',
        ]);
        $this->brand = AsabBrand::create([
            'company_id' => $this->company->id,
            'name' => 'Brand Day9',
            'sub_status' => 'active',
            'status' => 'active',
        ]);
        $this->branch = Branch::factory()->create([
            'name' => 'Branch Day9',
            'asab_brand_id' => $this->brand->id,
            'asab_company_id' => $this->company->id,
        ]);

        $this->companyAdmin = $this->makeUser('admin@day9.test', 'company-admin', 'all');
        $this->accountant = $this->makeUser('acc@day9.test', 'accountant', 'all');
        $this->head = $this->makeUser('head@day9.test', 'head', 'all');
    }

    private function makeUser(string $email, string $roleKey, string $scope, ?string $branchId = null): AsabUser
    {
        $user = AsabUser::create([
            'company_id' => $this->company->id,
            'name' => $email,
            'email' => $email,
            'password' => 'synthetic-password',
            'status' => 'active',
        ]);
        AsabUserRole::create([
            'user_id' => $user->id,
            'role_key' => $roleKey,
            'scope' => $scope,
            'branch_ids' => $branchId ? [$branchId] : null,
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $user->id,
            'role_key' => $roleKey,
            'branch_id' => $branchId,
            'status' => 'active',
        ]);

        return $user;
    }

    public function test_ac62_ac68_company_membership_archival_revokes_access_and_preserves_balance_and_pending_settlement(): void
    {
        $memberUser = $this->makeUser('member@day9.test', 'accountant', 'branch', $this->branch->id);
        $memberCu = CompanyUser::where('company_id', $this->company->id)->where('user_id', $memberUser->id)->firstOrFail();
        $token = $memberUser->createToken('web')->plainTextToken;

        $emp = Employee::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'asab_user_id' => $memberUser->id,
            'emp_number' => 'EMP-0062',
            'name' => 'Terminated Member',
            'role' => 'accountant',
            'status' => 'active',
        ]);

        EmployeeMovement::create([
            'employee_id' => $emp->id,
            'movement_type' => 'debit',
            'amount' => 15000,
            'category' => 'shortage',
            'ref' => 'SHORT-62',
            'description' => 'Pending shortage',
            'movement_date' => now(),
            'created_by_id' => $this->accountant->id,
        ]);

        $pendingSettlement = EmployeeSettlementRequest::create([
            'company_id' => $this->company->id,
            'employee_id' => $emp->id,
            'original_balance_halalas' => -15000,
            'amount_halalas' => 5000,
            'direction' => 'credit',
            'is_full_settlement' => false,
            'reason' => 'Partial before termination',
            'status' => 'pending',
            'created_by_user_id' => $this->accountant->id,
        ]);

        $this->withToken($token)->getJson('/api/v1/accountant/employees')->assertOk();

        // Archive membership
        $this->actingAs($this->companyAdmin, 'sanctum')
            ->deleteJson("/api/v1/company/me/users/{$memberCu->id}")
            ->assertNoContent();

        $this->assertSame('archived', $memberCu->fresh()->status);
        $this->assertSame(0, $memberUser->tokens()->count());

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/accountant/employees')->assertUnauthorized();

        // Balance, movement, and pending settlement remain intact under employee name
        $this->assertSame('pending', $pendingSettlement->fresh()->status);
        $this->assertSame($emp->id, $pendingSettlement->fresh()->employee_id);
        $this->assertSame(1, EmployeeMovement::where('employee_id', $emp->id)->count());

        $this->actingAs($this->accountant, 'sanctum')
            ->getJson("/api/v1/accountant/employees/{$emp->id}/statement")
            ->assertOk()
            ->assertJsonPath('balanceHalalas', -15000)
            ->assertJsonPath('settlementStatus', 'under_review');
    }

    public function test_ac64_ac65_ac66_ac69_terminated_cashier_pending_handover_and_custody_not_auto_transferred_or_attributed(): void
    {
        $manager = BranchManager::factory()->create(['branch_id' => $this->branch->id, 'status' => 'active']);
        $cashier = Cashier::factory()->create(['branch_id' => $this->branch->id, 'created_by' => $manager->id, 'status' => 'active']);
        $plain = $cashier->createToken('mobile')->plainTextToken;

        $template = Shift::create([
            'name' => 'Morning', 'branch_id' => $this->branch->id,
            'start_time' => '08:00', 'end_time' => '16:00', 'is_active' => true,
        ]);
        $shift = CashierShift::factory()->create([
            'cashier_id' => $cashier->id, 'shift_id' => $template->id,
            'shift_date' => today()->subDay(), 'status' => ShiftStatus::COMPLETED,
            'actual_end_time' => now()->subDay(),
            'cash_collected' => 300.00, 'total_sales' => 300.00, 'card_payments' => 0, 'closing_balance' => 300.00,
        ]);
        $rev = app(ShiftReportRevisionService::class)->recordCashierRevision($shift, 'cashier', $cashier->id, 0);
        DB::transaction(fn () => app(ShiftCashCountService::class)->record($shift, $rev, 30000, 0, 0, 30000));

        BranchManagerShift::query()->firstOrNew([
            'branch_manager_id' => $manager->id, 'branch_id' => $this->branch->id, 'shift_date' => today()->toDateString(),
        ])->fill(['status' => 'active', 'cash_collected' => '300.00'])->save();

        ShiftHandoverStatus::create([
            'cashier_shift_id' => $shift->id, 'status' => HandoverStatus::PENDING, 'manager_approval_status' => 'pending',
        ]);
        $handover = CashierShiftHandover::create([
            'cashier_shift_id' => $shift->id, 'handover_to_id' => $manager->id, 'handover_to_type' => 'branch_manager',
            'handover_amount' => 300.00, 'handover_date' => today()->subDay()->toDateString(),
            'handover_time' => now()->subDay(), 'status' => 'pending', 'report_revision_id' => $rev->id,
        ]);

        CashierCustodyTransaction::create([
            'cashier_id' => $cashier->id, 'transaction_type' => 'Cash Collected', 'amount' => 380.00,
            'is_cash_in' => true, 'transaction_date' => now(),
        ]);

        // Terminate cashier access
        $cashier->update(['status' => 'deactivated']);
        $this->app['auth']->forgetGuards();
        $this->withToken($plain)->getJson('/api/cashier/my-info')->assertUnauthorized();

        // Pending handover and custody stay under cashier without auto-transfer to manager
        $this->assertSame('pending', $handover->fresh()->status);
        $this->assertSame($cashier->id, $handover->fresh()->cashierShift->cashier_id);
        $this->assertSame(0, PersonalLedgerTransaction::where('related_handover_id', $handover->id)->count());

        // Manager follows up and confirms receipt — attributed to manager, not deactivated cashier
        app(HandoverService::class)->approveHandover($shift, $manager->id, get_class($manager), null, '300.00');
        $receipt = CashierShiftHandoverReceipt::query()->sole();
        $this->assertSame($manager->id, $receipt->receiving_branch_manager_id);
        $this->assertSame(1, PersonalLedgerTransaction::where('related_handover_id', $handover->id)->count());
        // Cashier's own 80.00 custody remains under cashier, not transferred to manager
        $this->assertSame(
            80.0,
            round((float) CashierCustodyTransaction::where('cashier_id', $cashier->id)
                ->selectRaw('SUM(CASE WHEN is_cash_in = 1 THEN amount ELSE -amount END) as b')->value('b'), 2)
        );
    }

    public function test_ac67_completed_operations_do_not_block_membership_termination_and_preserve_history(): void
    {
        $memberUser = $this->makeUser('completed@day9.test', 'accountant', 'all');
        $memberCu = CompanyUser::where('company_id', $this->company->id)->where('user_id', $memberUser->id)->firstOrFail();

        $emp = Employee::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'asab_user_id' => $memberUser->id,
            'emp_number' => 'EMP-0067',
            'name' => 'Completed Member',
            'role' => 'accountant',
            'status' => 'active',
        ]);

        $movementDate = now()->subDays(5)->startOfSecond();
        $debit = EmployeeMovement::create([
            'employee_id' => $emp->id,
            'movement_type' => 'debit',
            'amount' => 2500,
            'category' => 'shortage',
            'ref' => 'SHORT-67',
            'description' => 'Settled shortage',
            'movement_date' => $movementDate,
            'created_by_id' => $this->accountant->id,
        ]);
        $credit = EmployeeMovement::create([
            'employee_id' => $emp->id,
            'movement_type' => 'credit',
            'amount' => 2500,
            'category' => 'settlement',
            'ref' => 'SETTLE-67',
            'description' => 'Completed settlement',
            'movement_date' => $movementDate->copy()->addHour(),
            'created_by_id' => $this->head->id,
        ]);

        $this->actingAs($this->companyAdmin, 'sanctum')
            ->deleteJson("/api/v1/company/me/users/{$memberCu->id}")
            ->assertNoContent();

        $this->assertSame('archived', $memberCu->fresh()->status);
        $this->assertSame($this->accountant->id, $debit->fresh()->created_by_id);
        $this->assertSame($this->head->id, $credit->fresh()->created_by_id);
        $this->assertSame($movementDate->toDateTimeString(), $debit->fresh()->movement_date->toDateTimeString());
    }

    public function test_xt11_partial_settlement_then_50_01_full_settlement_and_replay_idempotency(): void
    {
        $emp = Employee::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'emp_number' => 'EMP-0011',
            'name' => 'XT11 Employee',
            'role' => 'cashier',
            'status' => 'active',
        ]);

        // 100.01 SAR liability = 10001 halalas
        EmployeeMovement::create([
            'employee_id' => $emp->id,
            'movement_type' => 'debit',
            'amount' => 10001,
            'category' => 'shortage',
            'ref' => 'SHORT-XT11',
            'description' => 'XT11 liability 100.01',
            'movement_date' => now(),
            'created_by_id' => $this->accountant->id,
        ]);

        // Step 1: Partial settlement 50.00 SAR (5000 halalas)
        $partialKey = (string) Str::uuid();
        $partialRes = $this->actingAs($this->accountant, 'sanctum')
            ->withHeader('Idempotency-Key', $partialKey)
            ->postJson("/api/v1/accountant/employees/{$emp->id}/settle-balance", [
                'amountHalalas' => 5000,
                'reason' => 'Partial settlement 50.00',
            ])
            ->assertCreated();
        $partialId = $partialRes->json('id');

        $this->actingAs($this->head, 'sanctum')
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/accountant/employee-settlements/{$partialId}/approve")
            ->assertOk()
            ->assertJsonPath('status', 'approved')
            ->assertJsonPath('balanceHalalas', -5001);

        // Step 2: Full settlement of remaining 50.01 SAR (5001 halalas)
        $fullCreateKey = (string) Str::uuid();
        $fullRes = $this->actingAs($this->accountant, 'sanctum')
            ->withHeader('Idempotency-Key', $fullCreateKey)
            ->postJson("/api/v1/accountant/employees/{$emp->id}/settle-balance", [
                'amountHalalas' => 5001,
                'reason' => 'Final settlement 50.01',
            ])
            ->assertCreated();
        $fullId = $fullRes->json('id');

        $approveKey = (string) Str::uuid();
        $this->actingAs($this->head, 'sanctum')
            ->withHeader('Idempotency-Key', $approveKey)
            ->postJson("/api/v1/accountant/employee-settlements/{$fullId}/approve")
            ->assertOk()
            ->assertJsonPath('status', 'approved')
            ->assertJsonPath('balanceHalalas', 0);

        // Replay with same Idempotency-Key -> 200, no duplicate movement
        $this->actingAs($this->head, 'sanctum')
            ->withHeader('Idempotency-Key', $approveKey)
            ->postJson("/api/v1/accountant/employee-settlements/{$fullId}/approve")
            ->assertOk()
            ->assertJsonPath('status', 'approved');

        // Replay with new Idempotency-Key -> 409 REQUEST_ALREADY_PROCESSED, no duplicate movement
        $this->actingAs($this->head, 'sanctum')
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/accountant/employee-settlements/{$fullId}/approve")
            ->assertStatus(409);

        // Verify balance is zero exactly once with full approval trail
        $approvedReq = EmployeeSettlementRequest::findOrFail($fullId);
        $this->assertSame('approved', $approvedReq->status);
        $this->assertSame($this->head->id, $approvedReq->reviewed_by_user_id);
        $this->assertNotNull($approvedReq->reviewed_at);
        $this->assertNotNull($approvedReq->movement_id);
        $this->assertSame(2, EmployeeMovement::where('employee_id', $emp->id)->where('category', 'settlement')->count());

        $this->actingAs($this->accountant, 'sanctum')
            ->getJson("/api/v1/accountant/employees/{$emp->id}/statement")
            ->assertOk()
            ->assertJsonPath('balanceHalalas', 0)
            ->assertJsonPath('settlementStatus', 'approved');
    }
}
