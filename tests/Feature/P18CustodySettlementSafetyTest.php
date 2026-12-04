<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CashCustody;
use Modules\Admin\Models\CashTransaction;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Employee;
use Modules\Admin\Models\EmployeeMovement;
use Modules\Admin\Models\EmployeeSettlementRequest;
use Modules\Branch\Models\Branch;
use Tests\TestCase;

class P18CustodySettlementSafetyTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $company;

    private AsabBrand $brand;

    private Branch $branchA;

    private Branch $branchB;

    private AsabUser $accountant;

    private AsabUser $headAll;

    private AsabUser $headBranchA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = AsabCompany::create(['name' => 'P18 Co', 'plan' => 'Professional', 'status' => 'active']);
        $this->brand = AsabBrand::create(['company_id' => $this->company->id, 'name' => 'Brand P18', 'sub_status' => 'active', 'status' => 'active']);
        $this->branchA = Branch::factory()->create(['name' => 'Branch A', 'asab_brand_id' => $this->brand->id, 'asab_company_id' => $this->company->id]);
        $this->branchB = Branch::factory()->create(['name' => 'Branch B', 'asab_brand_id' => $this->brand->id, 'asab_company_id' => $this->company->id]);

        $this->accountant = $this->makeUser('acc@p18.test', 'accountant', 'all');
        $this->headAll = $this->makeUser('head-all@p18.test', 'head', 'all');
        $this->headBranchA = $this->makeUser('head-a@p18.test', 'head', 'branch', [$this->branchA->id]);
    }

    private function makeUser(string $email, string $roleKey, string $scope, array $branchIds = []): AsabUser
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
            'branch_ids' => $branchIds ?: null,
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $user->id,
            'role_key' => $roleKey,
            'status' => 'active',
        ]);

        return $user;
    }

    public function test_branch_scoped_head_cannot_approve_or_reject_foreign_branch_settlement(): void
    {
        $empA = Employee::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'emp_number' => 'P18-A1',
            'name' => 'Emp A',
            'role' => 'cashier',
            'status' => 'active',
        ]);
        $empB = Employee::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branchB->id,
            'emp_number' => 'P18-B1',
            'name' => 'Emp B',
            'role' => 'cashier',
            'status' => 'active',
        ]);

        EmployeeMovement::create([
            'employee_id' => $empA->id,
            'movement_type' => 'debit',
            'amount' => 10000,
            'category' => 'shortage',
            'ref' => 'REF-A1',
            'description' => 'Shortage A',
            'movement_date' => now(),
            'created_by_id' => $this->accountant->id,
        ]);
        EmployeeMovement::create([
            'employee_id' => $empB->id,
            'movement_type' => 'debit',
            'amount' => 10000,
            'category' => 'shortage',
            'ref' => 'REF-B1',
            'description' => 'Shortage B',
            'movement_date' => now(),
            'created_by_id' => $this->accountant->id,
        ]);

        $reqA = EmployeeSettlementRequest::create([
            'company_id' => $this->company->id,
            'employee_id' => $empA->id,
            'original_balance_halalas' => -10000,
            'amount_halalas' => 10000,
            'direction' => 'credit',
            'is_full_settlement' => true,
            'reason' => 'Settle A',
            'status' => 'pending',
            'created_by_user_id' => $this->accountant->id,
        ]);
        $reqB = EmployeeSettlementRequest::create([
            'company_id' => $this->company->id,
            'employee_id' => $empB->id,
            'original_balance_halalas' => -10000,
            'amount_halalas' => 10000,
            'direction' => 'credit',
            'is_full_settlement' => true,
            'reason' => 'Settle B',
            'status' => 'pending',
            'created_by_user_id' => $this->accountant->id,
        ]);

        // Branch-A scoped head CANNOT approve or reject Branch-B settlement
        $this->actingAs($this->headBranchA, 'sanctum')
            ->postJson("/api/v1/company/me/employee-settlements/{$reqB->id}/approve")
            ->assertNotFound();

        $this->actingAs($this->headBranchA, 'sanctum')
            ->postJson("/api/v1/company/me/employee-settlements/{$reqB->id}/reject", ['reason' => 'Out of scope'])
            ->assertNotFound();

        $this->assertSame('pending', $reqB->fresh()->status);
        $this->assertSame(1, EmployeeMovement::where('employee_id', $empB->id)->count());

        // Positive control: Branch-A scoped head CAN approve Branch-A settlement once
        $key = (string) Str::uuid();
        $this->actingAs($this->headBranchA, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson("/api/v1/accountant/employee-settlements/{$reqA->id}/approve")
            ->assertOk()
            ->assertJsonPath('status', 'approved');

        // Idempotent replay does NOT create a second settlement movement
        $this->actingAs($this->headBranchA, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson("/api/v1/accountant/employee-settlements/{$reqA->id}/approve")
            ->assertOk();

        $this->assertSame(2, EmployeeMovement::where('employee_id', $empA->id)->count());
    }

    public function test_cash_custody_debit_overdraw_and_idempotency_replay_on_root_route(): void
    {
        $owner = AsabUser::create([
            'company_id' => $this->company->id,
            'name' => 'owner@p18.test',
            'email' => 'owner@p18.test',
            'password' => 'synthetic-password',
            'status' => 'active',
        ]);
        AsabUserRole::create([
            'user_id' => $owner->id,
            'role_key' => 'owner',
            'scope' => 'brand',
            'brand_ids' => [$this->brand->id],
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $owner->id,
            'role_key' => 'owner',
            'status' => 'active',
        ]);
        $this->brand->update(['owner_user_id' => $owner->id]);

        $custody = CashCustody::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'custodian_name' => 'Custodian A',
            'amount' => 100,
            'used' => 0,
            'status' => 'active',
        ]);

        $key = (string) Str::uuid();
        $this->actingAs($owner, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson("/api/v1/company/me/cash-custody/{$custody->id}/transactions", [
                'txnType' => 'debit',
                'amount' => 80,
                'description' => 'Disbursement 1',
            ])
            ->assertCreated();

        // Replay with same Idempotency-Key does not debit again
        $this->actingAs($owner, 'sanctum')
            ->withHeader('Idempotency-Key', $key)
            ->postJson("/api/v1/company/me/cash-custody/{$custody->id}/transactions", [
                'txnType' => 'debit',
                'amount' => 80,
                'description' => 'Disbursement 1',
            ])
            ->assertCreated();

        $this->assertSame(80, (int) $custody->fresh()->used);
        $this->assertSame(1, CashTransaction::where('custody_id', $custody->id)->count());

        // Second debit of 80 exceeds remaining 20 -> 422 CUSTODY_OVERDRAWN
        $this->actingAs($owner, 'sanctum')
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/company/me/cash-custody/{$custody->id}/transactions", [
                'txnType' => 'debit',
                'amount' => 80,
                'description' => 'Disbursement 2',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'CUSTODY_OVERDRAWN');

        $this->assertSame(80, (int) $custody->fresh()->used);
        $this->assertSame(1, CashTransaction::where('custody_id', $custody->id)->count());
    }
}
