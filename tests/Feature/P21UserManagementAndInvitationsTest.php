<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabRestaurant;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanySubscription;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Plan;
use Modules\Branch\Models\Branch;
use Tests\TestCase;

class P21UserManagementAndInvitationsTest extends TestCase
{
    use RefreshDatabase;

    private AsabUser $platformAdmin;
    private AsabUser $companyAdminA;
    private CompanyUser $companyAdminAMembership;
    private AsabCompany $companyA;
    private AsabCompany $companyB;
    private AsabBrand $brandA;
    private AsabBrand $brandB;
    private Branch $branchA;
    private Branch $branchB;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->platformAdmin = AsabUser::create([
            'name' => 'Platform Admin',
            'email' => 'p21-sysadmin@asab.test',
            'password' => 'SecurePass123!',
            'status' => 'active',
        ]);
        AsabUserRole::create([
            'user_id' => $this->platformAdmin->id,
            'role_key' => 'admin',
            'scope' => 'all',
        ]);

        $this->companyA = AsabCompany::create([
            'name' => 'Alpha Foods Co',
            'plan' => 'Enterprise',
            'status' => 'active',
        ]);
        $planA = Plan::create([
            'code' => 'p21-ent-'.Str::lower(Str::random(6)),
            'name_ar' => 'باقة إنتربرايز',
            'name_en' => 'Enterprise',
            'price_monthly' => 0,
            'price_annual' => 0,
            'max_brands' => 10,
            'max_restaurants' => 20,
            'max_branches' => 50,
            'max_users' => 100,
            'storage_gb' => null,
            'modules_included' => [],
            'status' => 'active',
            'sort_order' => 1,
        ]);
        CompanySubscription::create([
            'company_id' => $this->companyA->id,
            'plan_id' => $planA->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'current_period_start' => now(),
            'current_period_end' => now()->addMonth(),
            'start_date' => now(),
            'auto_renew' => false,
        ]);

        $this->brandA = AsabBrand::create([
            'company_id' => $this->companyA->id,
            'name' => 'Alpha Burger',
            'abbr' => 'AB',
        ]);
        $restA = AsabRestaurant::create([
            'company_id' => $this->companyA->id,
            'brand_id' => $this->brandA->id,
            'name' => 'Alpha Burger Main',
        ]);
        $this->branchA = Branch::create([
            'id' => (string) Str::uuid(),
            'name' => 'Alpha Riyadh Branch',
            'location' => 'Riyadh',
            'asab_company_id' => $this->companyA->id,
            'asab_brand_id' => $this->brandA->id,
            'asab_restaurant_id' => $restA->id,
        ]);

        $this->companyAdminA = AsabUser::create([
            'company_id' => $this->companyA->id,
            'name' => 'Company Admin Alpha',
            'email' => 'ca-alpha@asab.test',
            'phone' => '+966500000001',
            'password' => 'SecurePass123!',
            'status' => 'active',
        ]);
        AsabUserRole::create([
            'user_id' => $this->companyAdminA->id,
            'role_key' => 'company-admin',
            'scope' => 'all',
        ]);
        $this->companyAdminAMembership = CompanyUser::create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->companyAdminA->id,
            'role_key' => 'company-admin',
            'status' => 'active',
        ]);

        // Isolated Company B
        $this->companyB = AsabCompany::create([
            'name' => 'Beta Foods Co',
            'status' => 'active',
        ]);
        $this->brandB = AsabBrand::create([
            'company_id' => $this->companyB->id,
            'name' => 'Beta Pizza',
            'abbr' => 'BP',
        ]);
        $restB = AsabRestaurant::create([
            'company_id' => $this->companyB->id,
            'brand_id' => $this->brandB->id,
            'name' => 'Beta Pizza Main',
        ]);
        $this->branchB = Branch::create([
            'id' => (string) Str::uuid(),
            'name' => 'Beta Jeddah Branch',
            'location' => 'Jeddah',
            'asab_company_id' => $this->companyB->id,
            'asab_brand_id' => $this->brandB->id,
            'asab_restaurant_id' => $restB->id,
        ]);
        $userB = AsabUser::create([
            'company_id' => $this->companyB->id,
            'name' => 'Foreign Beta User',
            'email' => 'foreign-beta@asab.test',
            'password' => 'SecurePass123!',
            'status' => 'active',
        ]);
        AsabUserRole::create([
            'user_id' => $userB->id,
            'role_key' => 'accountant',
            'scope' => 'brand',
            'brand_ids' => [$this->brandB->id],
        ]);
        CompanyUser::create([
            'company_id' => $this->companyB->id,
            'user_id' => $userB->id,
            'role_key' => 'accountant',
            'brand_id' => $this->brandB->id,
            'status' => 'active',
        ]);
    }

    public function test_company_users_25_plus_pagination_search_filters_status_and_tenant_isolation(): void
    {
        // Seed 26 additional synthetic members in Company A (27 total with companyAdminA):
        // 15 active accountants, 6 inactive branch managers, 3 archived heads, 2 invited procurement.
        for ($i = 1; $i <= 26; $i++) {
            $role = match (true) {
                $i <= 15 => 'accountant',
                $i <= 21 => 'branch',
                $i <= 24 => 'head',
                default => 'procurement',
            };
            $status = match (true) {
                $i <= 15 => 'active',
                $i <= 21 => 'inactive',
                $i <= 24 => 'archived',
                default => 'invited',
            };

            $u = AsabUser::create([
                'company_id' => $this->companyA->id,
                'name' => sprintf('Synthetic Member %02d', $i),
                'email' => sprintf('synth-%02d@alpha.test', $i),
                'phone' => sprintf('+9665011100%02d', $i),
                'password' => 'SecurePass123!',
                'status' => $status === 'active' ? 'active' : 'inactive',
            ]);
            AsabUserRole::create([
                'user_id' => $u->id,
                'role_key' => $role,
                'scope' => $role === 'branch' ? 'branch' : ($role === 'accountant' ? 'brand' : 'all'),
                'brand_ids' => $role === 'accountant' ? [$this->brandA->id] : [],
                'branch_ids' => $role === 'branch' ? [$this->branchA->id] : [],
            ]);
            CompanyUser::create([
                'company_id' => $this->companyA->id,
                'user_id' => $u->id,
                'role_key' => $role,
                'brand_id' => $role === 'accountant' ? $this->brandA->id : null,
                'branch_id' => $role === 'branch' ? $this->branchA->id : null,
                'status' => $status,
            ]);
        }

        // Page 1 (pageSize=10) -> 10 items, total=27, totalPages=3
        $page1 = $this->actingAs($this->companyAdminA, 'sanctum')
            ->getJson('/api/v1/company/me/users?page=1&pageSize=10')
            ->assertStatus(200);
        $page1->assertJsonCount(10, 'data')
            ->assertJsonPath('meta.total', 27)
            ->assertJsonPath('meta.totalPages', 3)
            ->assertJsonPath('meta.activeCount', 16)
            ->assertJsonPath('meta.inactiveCount', 6)
            ->assertJsonPath('meta.archivedCount', 3);

        // Page 3 (pageSize=10) -> 7 items
        $this->actingAs($this->companyAdminA, 'sanctum')
            ->getJson('/api/v1/company/me/users?page=3&pageSize=10')
            ->assertStatus(200)
            ->assertJsonCount(7, 'data');

        // Search by email and name; foreign Company B user never appears
        $this->actingAs($this->companyAdminA, 'sanctum')
            ->getJson('/api/v1/company/me/users?search=synth-17@alpha.test')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Synthetic Member 17')
            ->assertJsonPath('data.0.roleKey', 'branch')
            ->assertJsonPath('data.0.branchName', 'Alpha Riyadh Branch')
            ->assertJsonPath('data.0.branchLabel', 'Alpha Riyadh Branch')
            ->assertJsonPath('data.0.status', 'inactive');

        $this->actingAs($this->companyAdminA, 'sanctum')
            ->getJson('/api/v1/company/me/users?search=foreign-beta')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0);

        // Distinguish archived vs inactive vs active vs invited
        $this->actingAs($this->companyAdminA, 'sanctum')
            ->getJson('/api/v1/company/me/users?status=archived')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.0.status', 'archived');

        $this->actingAs($this->companyAdminA, 'sanctum')
            ->getJson('/api/v1/company/me/users?status=inactive')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 6)
            ->assertJsonPath('data.0.status', 'inactive');

        // Role filter via roleKey and role alias
        $this->actingAs($this->companyAdminA, 'sanctum')
            ->getJson('/api/v1/company/me/users?roleKey=accountant')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 15)
            ->assertJsonPath('data.0.brandName', 'Alpha Burger');

        $this->actingAs($this->companyAdminA, 'sanctum')
            ->getJson('/api/v1/company/me/users?role=procurement')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 2);
    }

    public function test_admin_users_25_plus_pagination_and_archived_vs_inactive(): void
    {
        for ($i = 1; $i <= 25; $i++) {
            $u = AsabUser::create([
                'company_id' => $this->companyA->id,
                'name' => sprintf('Admin List User %02d', $i),
                'email' => sprintf('admin-list-%02d@alpha.test', $i),
                'password' => 'SecurePass123!',
                'status' => $i <= 20 ? 'active' : 'inactive',
            ]);
            AsabUserRole::create([
                'user_id' => $u->id,
                'role_key' => 'accountant',
                'scope' => 'brand',
                'brand_ids' => [$this->brandA->id],
            ]);
            if ($i > 22) {
                $u->delete(); // soft-deleted => archived
            }
        }

        // Non-archived total: platformAdmin + companyAdminA + userB + 22 non-deleted = 25
        $this->actingAs($this->platformAdmin, 'sanctum')
            ->getJson('/api/v1/admin/users?page=1&pageSize=15')
            ->assertStatus(200)
            ->assertJsonCount(15, 'data')
            ->assertJsonPath('meta.total', 25)
            ->assertJsonPath('meta.totalPages', 2);

        $this->actingAs($this->platformAdmin, 'sanctum')
            ->getJson('/api/v1/admin/users?page=2&pageSize=15')
            ->assertStatus(200)
            ->assertJsonCount(10, 'data');

        // Inactive (not archived): 2 (i=21, 22)
        $this->actingAs($this->platformAdmin, 'sanctum')
            ->getJson('/api/v1/admin/users?status=inactive')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.status', 'inactive');

        // Archived (soft-deleted): 3 (i=23, 24, 25)
        $this->actingAs($this->platformAdmin, 'sanctum')
            ->getJson('/api/v1/admin/users?status=archived')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.0.status', 'archived');
    }

    public function test_ca41_real_lookups_and_accountant_branch_manager_invitations_plus_last_admin_guard(): void
    {
        // Real brands & branches lookups scoped to Company A
        $brandsRes = $this->actingAs($this->companyAdminA, 'sanctum')
            ->getJson('/api/v1/company/me/lookups/brands')
            ->assertStatus(200);
        $brandsRes->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->brandA->id)
            ->assertJsonPath('data.0.name', 'Alpha Burger');

        $branchesRes = $this->actingAs($this->companyAdminA, 'sanctum')
            ->getJson('/api/v1/company/me/lookups/branches')
            ->assertStatus(200);
        $branchesRes->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->branchA->id)
            ->assertJsonPath('data.0.name', 'Alpha Riyadh Branch');

        // Accountant invitation requires brandId
        $this->actingAs($this->companyAdminA, 'sanctum')
            ->postJson('/api/v1/company/invitations', [
                'name' => 'No Brand Acc',
                'email' => 'nobrand@alpha.test',
                'roleKey' => 'accountant',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_ROLE_SCOPE');

        $this->actingAs($this->companyAdminA, 'sanctum')
            ->postJson('/api/v1/company/invitations', [
                'name' => 'Valid Accountant',
                'email' => 'acc-invite@alpha.test',
                'roleKey' => 'accountant',
                'brandId' => $this->brandA->id,
            ])
            ->assertStatus(201)
            ->assertJsonPath('roleKey', 'accountant')
            ->assertJsonPath('brandId', $this->brandA->id);

        // Branch manager invitation requires branchId
        $this->actingAs($this->companyAdminA, 'sanctum')
            ->postJson('/api/v1/company/invitations', [
                'name' => 'No Branch Mgr',
                'email' => 'nobranch@alpha.test',
                'roleKey' => 'branch',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_ROLE_SCOPE');

        $this->actingAs($this->companyAdminA, 'sanctum')
            ->postJson('/api/v1/company/invitations', [
                'name' => 'Valid Branch Mgr',
                'email' => 'branch-invite@alpha.test',
                'roleKey' => 'branch',
                'branchId' => $this->branchA->id,
            ])
            ->assertStatus(201)
            ->assertJsonPath('roleKey', 'branch')
            ->assertJsonPath('branchId', $this->branchA->id);

        // Last-admin protection (BD-09/10/15): cannot demote, archive, or disable last company-admin
        $this->actingAs($this->companyAdminA, 'sanctum')
            ->patchJson("/api/v1/company/me/users/{$this->companyAdminAMembership->id}", ['roleKey' => 'head'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'LAST_ADMIN_CANNOT_DEMOTE');

        $this->actingAs($this->companyAdminA, 'sanctum')
            ->deleteJson("/api/v1/company/me/users/{$this->companyAdminAMembership->id}")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'LAST_ACTIVE_ADMIN');

        $this->actingAs($this->companyAdminA, 'sanctum')
            ->postJson("/api/v1/company/me/users/{$this->companyAdminAMembership->id}/toggle-status")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'CANNOT_DISABLE_SELF');

        // Archived member cannot be reactivated via toggle-status
        $archivedUser = AsabUser::create([
            'company_id' => $this->companyA->id,
            'name' => 'Archived Member',
            'email' => 'archived@alpha.test',
            'password' => 'SecurePass123!',
            'status' => 'inactive',
        ]);
        $archivedCu = CompanyUser::create([
            'company_id' => $this->companyA->id,
            'user_id' => $archivedUser->id,
            'role_key' => 'head',
            'status' => 'archived',
        ]);
        $this->actingAs($this->companyAdminA, 'sanctum')
            ->postJson("/api/v1/company/me/users/{$archivedCu->id}/toggle-status")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'CANNOT_TOGGLE_ARCHIVED');
    }
}
