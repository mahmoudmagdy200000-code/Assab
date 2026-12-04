<?php

namespace Tests\Feature\Company;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabIdentityMap;
use Modules\Admin\Models\AsabRestaurant;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanySubscription;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Operation;
use Modules\Admin\Models\Plan;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\Shift\Models\Shift;
use Tests\TestCase;

class P13BranchApprovalManagerEligibilityTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $companyA;
    private AsabCompany $companyB;
    private AsabBrand $brandA;
    private AsabRestaurant $restA;
    private Branch $approvedBranch1;
    private Branch $approvedBranch2;
    private AsabUser $companyAdminA;
    private AsabUser $accountantA;
    private AsabUser $branchMgr1;
    private CompanyUser $branchMgr1Membership;
    private BranchManager $legacyMgr1;
    private AsabUser $branchMgr2;
    private CompanyUser $branchMgr2Membership;
    private BranchManager $legacyMgr2;
    private AsabUser $foreignMgrB;
    private AsabUser $platformAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $plan = Plan::create([
            'code' => 'professional',
            'name_ar' => 'احترافي',
            'name_en' => 'Professional',
            'price_monthly' => 200,
            'price_annual' => 2000,
            'annual_discount_pct' => 10,
            'max_branches' => 20,
            'max_users' => 50,
            'max_brands' => 10,
            'max_restaurants' => 20,
            'storage_gb' => 10,
            'modules_included' => ['sales', 'expenses'],
            'status' => 'active',
            'sort_order' => 1,
        ]);

        $this->companyA = AsabCompany::create(['name' => 'P13 Co A', 'plan' => 'Professional', 'status' => 'active']);
        $this->companyB = AsabCompany::create(['name' => 'P13 Co B', 'plan' => 'Professional', 'status' => 'active']);

        CompanySubscription::create([
            'company_id' => $this->companyA->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'billing_cycle' => 'annual',
            'current_period_start' => now(),
            'current_period_end' => now()->addYear(),
            'start_date' => now(),
            'auto_renew' => true,
        ]);

        $this->brandA = AsabBrand::create(['company_id' => $this->companyA->id, 'name' => 'Brand A', 'abbr' => 'BA', 'color' => '#111111', 'status' => 'active']);
        $this->restA = AsabRestaurant::create(['company_id' => $this->companyA->id, 'brand_id' => $this->brandA->id, 'name' => 'Rest A', 'city' => 'Riyadh', 'status' => 'active']);

        $this->approvedBranch1 = Branch::create([
            'name' => 'Approved Branch 1',
            'location' => 'Riyadh',
            'city' => 'Riyadh',
            'status' => 'active',
            'is_active' => true,
            'asab_review_status' => 'approved',
            'asab_company_id' => $this->companyA->id,
            'asab_brand_id' => $this->brandA->id,
            'asab_restaurant_id' => $this->restA->id,
        ]);

        $this->approvedBranch2 = Branch::create([
            'name' => 'Approved Branch 2',
            'location' => 'Riyadh',
            'city' => 'Riyadh',
            'status' => 'active',
            'is_active' => true,
            'asab_review_status' => 'approved',
            'asab_company_id' => $this->companyA->id,
            'asab_brand_id' => $this->brandA->id,
            'asab_restaurant_id' => $this->restA->id,
        ]);

        $this->companyAdminA = AsabUser::create(['company_id' => $this->companyA->id, 'name' => 'CA A', 'email' => 'ca@p13.invalid', 'password' => 'secret-password', 'status' => 'active']);
        AsabUserRole::create(['user_id' => $this->companyAdminA->id, 'role_key' => 'company-admin', 'scope' => 'all']);
        CompanyUser::create(['company_id' => $this->companyA->id, 'user_id' => $this->companyAdminA->id, 'status' => 'active', 'role_key' => 'company-admin']);

        $this->accountantA = AsabUser::create(['company_id' => $this->companyA->id, 'name' => 'Acc A', 'email' => 'acc@p13.invalid', 'password' => 'secret-password', 'status' => 'active']);
        AsabUserRole::create(['user_id' => $this->accountantA->id, 'role_key' => 'accountant', 'scope' => 'brand', 'brand_ids' => [$this->brandA->id]]);
        CompanyUser::create(['company_id' => $this->companyA->id, 'user_id' => $this->accountantA->id, 'status' => 'active', 'role_key' => 'accountant', 'brand_id' => $this->brandA->id]);

        $this->branchMgr1 = AsabUser::create(['company_id' => $this->companyA->id, 'name' => 'Mgr One', 'email' => 'mgr1@p13.invalid', 'password' => 'secret-password', 'status' => 'active']);
        AsabUserRole::create(['user_id' => $this->branchMgr1->id, 'role_key' => 'branch', 'scope' => 'branch', 'branch_ids' => [$this->approvedBranch1->id]]);
        $this->branchMgr1Membership = CompanyUser::create(['company_id' => $this->companyA->id, 'user_id' => $this->branchMgr1->id, 'status' => 'active', 'role_key' => 'branch', 'branch_id' => $this->approvedBranch1->id]);
        $this->legacyMgr1 = BranchManager::create([
            'branch_id' => $this->approvedBranch1->id,
            'name' => 'Mgr One',
            'email' => 'mgr1@p13.invalid',
            'phone' => '0500000001',
            'password' => Hash::make('secret-password'),
            'status' => 'active',
            'is_first_login' => false,
        ]);
        AsabIdentityMap::create([
            'entity_type' => AsabIdentityMap::ENTITY_BRANCH_MANAGER,
            'dashboard_type' => 'asab_user',
            'dashboard_id' => $this->branchMgr1->id,
            'legacy_type' => 'branch_manager',
            'legacy_id' => $this->legacyMgr1->id,
            'company_id' => $this->companyA->id,
        ]);

        $this->branchMgr2 = AsabUser::create(['company_id' => $this->companyA->id, 'name' => 'Mgr Two', 'email' => 'mgr2@p13.invalid', 'password' => 'secret-password', 'status' => 'active']);
        AsabUserRole::create(['user_id' => $this->branchMgr2->id, 'role_key' => 'branch', 'scope' => 'branch', 'branch_ids' => [$this->approvedBranch2->id]]);
        $this->branchMgr2Membership = CompanyUser::create(['company_id' => $this->companyA->id, 'user_id' => $this->branchMgr2->id, 'status' => 'active', 'role_key' => 'branch', 'branch_id' => $this->approvedBranch2->id]);
        $this->legacyMgr2 = BranchManager::create([
            'branch_id' => $this->approvedBranch2->id,
            'name' => 'Mgr Two',
            'email' => 'mgr2@p13.invalid',
            'phone' => '0500000002',
            'password' => Hash::make('secret-password'),
            'status' => 'inactive',
            'is_first_login' => false,
        ]);
        AsabIdentityMap::create([
            'entity_type' => AsabIdentityMap::ENTITY_BRANCH_MANAGER,
            'dashboard_type' => 'asab_user',
            'dashboard_id' => $this->branchMgr2->id,
            'legacy_type' => 'branch_manager',
            'legacy_id' => $this->legacyMgr2->id,
            'company_id' => $this->companyA->id,
        ]);

        $this->foreignMgrB = AsabUser::create(['company_id' => $this->companyB->id, 'name' => 'Foreign Mgr', 'email' => 'foreign@p13.invalid', 'password' => 'secret-password', 'status' => 'active']);
        AsabUserRole::create(['user_id' => $this->foreignMgrB->id, 'role_key' => 'branch', 'scope' => 'all']);
        CompanyUser::create(['company_id' => $this->companyB->id, 'user_id' => $this->foreignMgrB->id, 'status' => 'active', 'role_key' => 'branch']);

        $this->platformAdmin = AsabUser::create(['company_id' => null, 'name' => 'Platform Admin', 'email' => 'sa@p13.invalid', 'password' => 'secret-password', 'status' => 'active']);
        AsabUserRole::create(['user_id' => $this->platformAdmin->id, 'role_key' => 'admin', 'scope' => 'all']);
    }

    public function test_pending_and_rejected_branch_cannot_be_activated_by_company_admin_or_move_manager_before_approval(): void
    {
        $createRes = $this->actingAs($this->companyAdminA, 'sanctum')
            ->postJson('/api/v1/company/me/branches', [
                'restaurantId' => $this->restA->id,
                'name' => 'Pending Branch',
                'city' => 'Riyadh',
                'managerUserId' => $this->branchMgr1->id,
            ]);

        $createRes->assertStatus(201);
        $pendingId = $createRes->json('id');
        $pendingBranch = Branch::findOrFail($pendingId);

        $this->assertEquals('pending_review', $pendingBranch->asab_review_status);
        $this->assertEquals('inactive', $pendingBranch->status);
        $this->assertFalse((bool) $pendingBranch->is_active);
        // Manager must NOT be moved to the pending branch before SA approval
        $this->assertEquals($this->approvedBranch1->id, $this->legacyMgr1->fresh()->branch_id);

        // Company Admin cannot bypass approval by patching status=active
        $patchRes = $this->actingAs($this->companyAdminA, 'sanctum')
            ->patchJson("/api/v1/company/me/branches/{$pendingId}", ['status' => 'active']);
        $patchRes->assertStatus(409);
        $patchRes->assertJsonPath('error.code', 'BRANCH_NOT_APPROVED');
        $this->assertEquals('inactive', $pendingBranch->fresh()->status);

        // Rejecting keeps manager on original branch and keeps branch inactive
        $rejectRes = $this->actingAs($this->platformAdmin, 'sanctum')
            ->postJson("/api/v1/admin/branch-requests/{$pendingId}/reject", ['reason' => 'Incomplete docs']);
        $rejectRes->assertOk();
        $this->assertEquals('rejected', $pendingBranch->fresh()->asab_review_status);
        $this->assertEquals('inactive', $pendingBranch->fresh()->status);
        $this->assertFalse((bool) $pendingBranch->fresh()->is_active);
        $this->assertEquals($this->approvedBranch1->id, $this->legacyMgr1->fresh()->branch_id);

        // Cannot re-approve an already rejected branch
        $this->actingAs($this->platformAdmin, 'sanctum')
            ->postJson("/api/v1/admin/branch-requests/{$pendingId}/approve")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'BRANCH_REVIEW_ALREADY_DECIDED');
    }

    public function test_mobile_login_blocked_for_unapproved_or_inactive_branch_and_allowed_after_approval(): void
    {
        $pendingBranch = Branch::create([
            'name' => 'Unapproved Mobile Branch',
            'location' => 'Riyadh',
            'city' => 'Riyadh',
            'status' => 'inactive',
            'is_active' => false,
            'asab_review_status' => 'pending_review',
            'asab_company_id' => $this->companyA->id,
            'asab_brand_id' => $this->brandA->id,
            'asab_restaurant_id' => $this->restA->id,
        ]);

        BranchManager::create([
            'branch_id' => $pendingBranch->id,
            'name' => 'Pending Mgr',
            'email' => 'pending-mgr@p13.invalid',
            'phone' => '0500000099',
            'password' => Hash::make('secret-password'),
            'status' => 'active',
            'is_first_login' => false,
        ]);

        $deniedLogin = $this->postJson('/api/v1/branch-manager/auth/login', [
            'identifier' => 'pending-mgr@p13.invalid',
            'password' => 'secret-password',
        ]);
        $this->assertContains($deniedLogin->status(), [401, 403]);

        // Approve branch -> mobile login now succeeds
        $this->actingAs($this->platformAdmin, 'sanctum')
            ->postJson("/api/v1/admin/branch-requests/{$pendingBranch->id}/approve")
            ->assertOk();

        $allowedLogin = $this->postJson('/api/v1/branch-manager/auth/login', [
            'identifier' => 'pending-mgr@p13.invalid',
            'password' => 'secret-password',
        ]);
        $allowedLogin->assertOk();
    }

    public function test_manager_transfer_rejects_membership_id_non_manager_foreign_and_pending_branch_and_preserves_history(): void
    {
        // Historical shift & operation on approvedBranch2
        $histShift = Shift::create([
            'branch_id' => $this->approvedBranch2->id,
            'name' => 'Historical Shift',
            'start_time' => '08:00:00',
            'end_time' => '16:00:00',
            'is_active' => true,
        ]);
        $histOp = Operation::create([
            'public_id' => 'OP-P13-001',
            'company_id' => $this->companyA->id,
            'brand_id' => $this->brandA->id,
            'branch_id' => $this->approvedBranch2->id,
            'module_key' => 'sales',
            'title' => 'Prior Sale',
            'amount' => 30000,
            'status' => Operation::STATUS_APPROVED,
            'operation_date' => now()->toDateString(),
            'created_by_id' => $this->branchMgr2->id,
        ]);

        // 1. Sending membership_id (CompanyUser.id) instead of user_id must fail
        $this->assertNotEquals($this->branchMgr1->id, $this->branchMgr1Membership->id);
        $this->actingAs($this->companyAdminA, 'sanctum')
            ->postJson("/api/v1/company/me/branches/{$this->approvedBranch2->id}/transfer-manager", [
                'newManagerUserId' => $this->branchMgr1Membership->id,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_ROLE_SCOPE');

        // 2. Non-manager (accountant) must fail
        $this->actingAs($this->companyAdminA, 'sanctum')
            ->postJson("/api/v1/company/me/branches/{$this->approvedBranch2->id}/transfer-manager", [
                'newManagerUserId' => $this->accountantA->id,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_ROLE_SCOPE');

        // 3. Foreign company user must fail
        $this->actingAs($this->companyAdminA, 'sanctum')
            ->postJson("/api/v1/company/me/branches/{$this->approvedBranch2->id}/transfer-manager", [
                'newManagerUserId' => $this->foreignMgrB->id,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_ROLE_SCOPE');

        // 4. Pending destination branch must fail
        $pendingDest = Branch::create([
            'name' => 'Pending Dest',
            'location' => 'Riyadh',
            'city' => 'Riyadh',
            'status' => 'inactive',
            'is_active' => false,
            'asab_review_status' => 'pending_review',
            'asab_company_id' => $this->companyA->id,
            'asab_brand_id' => $this->brandA->id,
            'asab_restaurant_id' => $this->restA->id,
        ]);
        $this->actingAs($this->companyAdminA, 'sanctum')
            ->postJson("/api/v1/company/me/branches/{$pendingDest->id}/transfer-manager", [
                'newManagerUserId' => $this->branchMgr1->id,
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'BRANCH_NOT_APPROVED');

        // 5. Valid transfer with eligible active branch-manager user_id succeeds
        $okRes = $this->actingAs($this->companyAdminA, 'sanctum')
            ->postJson("/api/v1/company/me/branches/{$this->approvedBranch2->id}/transfer-manager", [
                'newManagerUserId' => $this->branchMgr1->id,
            ]);
        $okRes->assertOk();
        $okRes->assertJsonPath('managerUserId', $this->branchMgr1->id);

        $this->assertEquals($this->branchMgr1->id, $this->approvedBranch2->fresh()->asab_manager_user_id);
        $this->assertEquals($this->approvedBranch2->id, $this->branchMgr1Membership->fresh()->branch_id);
        $this->assertEquals($this->approvedBranch2->id, $this->legacyMgr1->fresh()->branch_id);

        // Historical shift & operation remain attached to approvedBranch2 (no auto-transfer)
        $this->assertEquals($this->approvedBranch2->id, $histShift->fresh()->branch_id);
        $this->assertEquals($this->approvedBranch2->id, $histOp->fresh()->branch_id);
        $this->assertEquals(30000, (int) $histOp->fresh()->amount);
    }
}
