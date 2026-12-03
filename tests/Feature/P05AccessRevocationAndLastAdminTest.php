<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Admin\Models\AdminSession;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabIdentityMap;
use Modules\Admin\Models\AsabRestaurant;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Services\MobileBranchScopeService;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\BrandOwner\Models\BrandManager;
use Modules\BrandOwner\Models\BrandOwner;
use Modules\Cashier\Models\Cashier;
use Modules\Shift\Enums\ShiftStatus;
use Modules\Shift\Models\CashierShift;
use Modules\Shift\Models\CashierShiftHandover;
use Modules\Shift\Models\Shift;
use Tests\TestCase;

class P05AccessRevocationAndLastAdminTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $companyA;
    private AsabCompany $companyB;
    private AsabUser $platformAdmin;
    private AsabUser $adminA1;
    private AsabUser $adminA2;
    private CompanyUser $cuAdminA1;
    private CompanyUser $cuAdminA2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->companyA = AsabCompany::create([
            'name' => 'Company Alpha',
            'plan' => 'Enterprise',
            'status' => 'active',
        ]);

        $this->companyB = AsabCompany::create([
            'name' => 'Company Beta',
            'plan' => 'Enterprise',
            'status' => 'active',
        ]);

        $this->platformAdmin = AsabUser::create([
            'name' => 'Platform Admin',
            'email' => 'platform-admin@p05.test',
            'password' => Hash::make('Secret123!'),
            'status' => 'active',
        ]);
        AsabUserRole::create([
            'user_id' => $this->platformAdmin->id,
            'role_key' => 'admin',
            'scope' => 'all',
        ]);

        $this->adminA1 = AsabUser::create([
            'name' => 'Admin A1',
            'email' => 'admin-a1@p05.test',
            'password' => Hash::make('Secret123!'),
            'status' => 'active',
            'company_id' => $this->companyA->id,
        ]);
        AsabUserRole::create([
            'user_id' => $this->adminA1->id,
            'role_key' => 'company-admin',
            'scope' => 'all',
        ]);
        $this->cuAdminA1 = CompanyUser::create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->adminA1->id,
            'role_key' => 'company-admin',
            'status' => 'active',
        ]);

        $this->adminA2 = AsabUser::create([
            'name' => 'Admin A2',
            'email' => 'admin-a2@p05.test',
            'password' => Hash::make('Secret123!'),
            'status' => 'active',
            'company_id' => $this->companyA->id,
        ]);
        AsabUserRole::create([
            'user_id' => $this->adminA2->id,
            'role_key' => 'company-admin',
            'scope' => 'all',
        ]);
        $this->cuAdminA2 = CompanyUser::create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->adminA2->id,
            'role_key' => 'company-admin',
            'status' => 'active',
        ]);
    }

    public function test_p05_r01_revoking_company_a_membership_stops_web_and_mobile_while_preserving_company_b(): void
    {
        $brandA = AsabBrand::create(['company_id' => $this->companyA->id, 'name' => 'Brand A', 'status' => 'active']);
        $restA = AsabRestaurant::create(['company_id' => $this->companyA->id, 'brand_id' => $brandA->id, 'name' => 'Rest A', 'status' => 'active']);
        $branchA = Branch::factory()->create([
            'asab_company_id' => $this->companyA->id,
            'asab_brand_id' => $brandA->id,
            'asab_restaurant_id' => $restA->id,
        ]);

        $user = AsabUser::create([
            'name' => 'Dual Member',
            'email' => 'dual@p05.test',
            'password' => Hash::make('Secret123!'),
            'status' => 'active',
            'company_id' => $this->companyA->id,
        ]);
        AsabUserRole::create([
            'user_id' => $user->id,
            'role_key' => 'branch',
            'scope' => 'branch',
            'branch_ids' => [$branchA->id],
        ]);
        $cuA = CompanyUser::create([
            'company_id' => $this->companyA->id,
            'user_id' => $user->id,
            'role_key' => 'branch',
            'branch_id' => $branchA->id,
            'status' => 'active',
        ]);
        $cuB = CompanyUser::create([
            'company_id' => $this->companyB->id,
            'user_id' => $user->id,
            'role_key' => 'accountant',
            'status' => 'active',
        ]);

        $mobileManager = BranchManager::factory()->create([
            'branch_id' => $branchA->id,
            'email' => 'dual@p05.test',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
            'status' => 'active',
            'is_first_login' => false,
        ]);
        AsabIdentityMap::create([
            'entity_type' => AsabIdentityMap::ENTITY_BRANCH_MANAGER,
            'dashboard_type' => 'asab_user',
            'dashboard_id' => $user->id,
            'company_id' => $this->companyA->id,
            'legacy_type' => 'branch_manager',
            'legacy_id' => $mobileManager->id,
            'match_method' => 'email',
            'linked_at' => now(),
        ]);

        $sessionA = AdminSession::create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'company_id' => $this->companyA->id,
            'generation' => 1,
            'expires_at' => now()->addDays(7),
        ]);
        $webTokenA = $user->createToken('web-a', ['asab:branch']);
        $webTokenA->accessToken->forceFill(['session_id' => $sessionA->id])->save();

        $sessionB = AdminSession::create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'company_id' => $this->companyB->id,
            'generation' => 1,
            'expires_at' => now()->addDays(7),
        ]);
        $webTokenB = $user->createToken('web-b', ['asab:accountant']);
        $webTokenB->accessToken->forceFill(['session_id' => $sessionB->id])->save();

        $mobileTokenA = $mobileManager->createToken('mobile-a')->plainTextToken;

        $this->actingAs($this->adminA1, 'sanctum')
            ->postJson("/api/v1/company/me/users/{$cuA->id}/toggle-status")
            ->assertOk()
            ->assertJson(['id' => $cuA->id, 'status' => 'inactive']);

        // Company A web & mobile tokens are revoked; Company B session & membership remain intact.
        $this->assertNotNull($sessionA->fresh()->revoked_at);
        $this->assertNull($sessionB->fresh()->revoked_at);
        $this->assertSame('active', $cuB->fresh()->status);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $webTokenA->accessToken->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $webTokenB->accessToken->id]);
        $this->assertSame(0, $mobileManager->tokens()->count());

        $this->app['auth']->forgetGuards();
        $this->withToken($webTokenA->plainTextToken)
            ->getJson('/api/v1/company/me/users')
            ->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->withToken($mobileTokenA)
            ->getJson('/api/branch-manager/cashiers')
            ->assertUnauthorized();

        // Even if a new token existed, ResolveTenant & EnsureAsabRole distinguish MEMBERSHIP_INACTIVE from WRONG_ROLE.
        $freshWebToken = $user->createToken('probe', ['*'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($freshWebToken)
            ->getJson('/api/v1/company/me/users')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'MEMBERSHIP_INACTIVE');

        // Unrelated WRONG_ROLE on active member returns WRONG_ROLE (not MEMBERSHIP_INACTIVE).
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->adminA1, 'sanctum')
            ->getJson('/api/v1/admin/users')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'WRONG_ROLE');
    }

    public function test_p05_r01_mobile_branch_scope_returns_empty_when_membership_or_company_inactive(): void
    {
        $brand = AsabBrand::create(['company_id' => $this->companyA->id, 'name' => 'Brand Scope', 'status' => 'active']);
        $rest = AsabRestaurant::create(['company_id' => $this->companyA->id, 'brand_id' => $brand->id, 'name' => 'Rest Scope', 'status' => 'active']);
        Branch::factory()->create([
            'asab_company_id' => $this->companyA->id,
            'asab_brand_id' => $brand->id,
            'asab_restaurant_id' => $rest->id,
        ]);

        $user = AsabUser::create([
            'name' => 'Owner User',
            'email' => 'owner@p05.test',
            'password' => Hash::make('Secret123!'),
            'status' => 'active',
            'company_id' => $this->companyA->id,
        ]);
        AsabUserRole::create([
            'user_id' => $user->id,
            'role_key' => 'brand-owner',
            'scope' => 'brand',
            'brand_ids' => [$brand->id],
        ]);
        $cu = CompanyUser::create([
            'company_id' => $this->companyA->id,
            'user_id' => $user->id,
            'role_key' => 'brand-owner',
            'brand_id' => $brand->id,
            'status' => 'active',
        ]);
        $owner = BrandOwner::create([
            'name' => 'Owner User',
            'email' => 'owner@p05.test',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
            'status' => 'active',
        ]);
        AsabIdentityMap::create([
            'entity_type' => AsabIdentityMap::ENTITY_BRAND_OWNER,
            'dashboard_type' => 'asab_user',
            'dashboard_id' => $user->id,
            'company_id' => $this->companyA->id,
            'legacy_type' => 'brand_owner',
            'legacy_id' => $owner->id,
            'match_method' => 'email',
            'linked_at' => now(),
        ]);

        $scopeService = app(MobileBranchScopeService::class);
        $this->assertNotEmpty($scopeService->visibleBranchIds($owner));

        $cu->update(['status' => 'inactive']);
        $this->assertSame([], $scopeService->visibleBranchIds($owner));

        $cu->update(['status' => 'active']);
        $this->companyA->update(['status' => 'suspended']);
        $this->assertSame([], $scopeService->visibleBranchIds($owner));
    }

    public function test_p05_r02_suspending_company_revokes_existing_sessions_and_blocks_requests(): void
    {
        $session = AdminSession::create([
            'id' => (string) Str::uuid(),
            'user_id' => $this->adminA1->id,
            'company_id' => $this->companyA->id,
            'generation' => 1,
            'expires_at' => now()->addDays(7),
        ]);
        $token = $this->adminA1->createToken('company-a-token', ['asab:company-admin']);
        $token->accessToken->forceFill(['session_id' => $session->id])->save();

        $this->actingAs($this->platformAdmin, 'sanctum')
            ->postJson("/api/v1/admin/companies/{$this->companyA->id}/suspend")
            ->assertOk();

        $this->assertSame('suspended', $this->companyA->fresh()->status);
        $this->assertNotNull($session->fresh()->revoked_at);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);

        // Even a freshly minted token for the suspended company is blocked at ResolveTenant / EnsureAsabRole.
        $probe = $this->adminA1->createToken('probe', ['*'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($probe)
            ->getJson('/api/v1/company/me/users')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'USER_INACTIVE');
    }

    public function test_p05_r03_admin_generic_update_inactive_revokes_sessions_and_protects_last_admin(): void
    {
        $branch = Branch::factory()->create(['asab_company_id' => $this->companyA->id]);
        $member = AsabUser::create([
            'name' => 'Branch User',
            'email' => 'branch-generic@p05.test',
            'password' => Hash::make('Secret123!'),
            'status' => 'active',
            'company_id' => $this->companyA->id,
        ]);
        AsabUserRole::create([
            'user_id' => $member->id,
            'role_key' => 'branch',
            'scope' => 'branch',
            'branch_ids' => [$branch->id],
        ]);
        CompanyUser::create([
            'company_id' => $this->companyA->id,
            'user_id' => $member->id,
            'role_key' => 'branch',
            'branch_id' => $branch->id,
            'status' => 'active',
        ]);

        $session = AdminSession::create([
            'id' => (string) Str::uuid(),
            'user_id' => $member->id,
            'company_id' => $this->companyA->id,
            'generation' => 1,
            'expires_at' => now()->addDays(7),
        ]);
        $token = $member->createToken('generic-test', ['asab:branch']);
        $token->accessToken->forceFill(['session_id' => $session->id])->save();

        $this->actingAs($this->platformAdmin, 'sanctum')
            ->patchJson("/api/v1/admin/users/{$member->id}", ['status' => 'inactive'])
            ->assertOk();

        $this->assertSame('inactive', $member->fresh()->status);
        $this->assertNotNull($session->fresh()->revoked_at);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->accessToken->id]);

        // Last company-admin cannot be deactivated via generic PATCH /admin/users/{id}.
        $this->cuAdminA2->update(['status' => 'inactive']);
        $this->actingAs($this->platformAdmin, 'sanctum')
            ->patchJson("/api/v1/admin/users/{$this->adminA1->id}", ['status' => 'inactive'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'LAST_ACTIVE_ADMIN');
        $this->assertSame('active', $this->adminA1->fresh()->status);
    }

    public function test_p05_r04_last_admin_cannot_be_suspended_archived_or_demoted(): void
    {
        // Suspend adminA2 (succeeds, leaving adminA1 as last active admin).
        $this->actingAs($this->platformAdmin, 'sanctum')
            ->actingAs($this->adminA1, 'sanctum')
            ->postJson("/api/v1/company/me/users/{$this->cuAdminA2->id}/toggle-status")
            ->assertOk()
            ->assertJson(['status' => 'inactive']);

        // Now adminA1 is the last active admin: cannot archive or demote adminA1.
        $this->actingAs($this->adminA2, 'sanctum')
            ->getJson('/api/v1/company/me/users')
            ->assertStatus(403);

        $this->actingAs($this->adminA1, 'sanctum')
            ->deleteJson("/api/v1/company/me/users/{$this->cuAdminA1->id}")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'LAST_ACTIVE_ADMIN');

        $this->actingAs($this->adminA1, 'sanctum')
            ->patchJson("/api/v1/company/me/users/{$this->cuAdminA1->id}", ['roleKey' => 'head'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'LAST_ADMIN_CANNOT_DEMOTE');

        $this->assertSame('active', $this->cuAdminA1->fresh()->status);
        $this->assertSame('company-admin', $this->cuAdminA1->fresh()->role_key);
    }

    public function test_p05_r05_suspending_manager_with_open_handover_stops_access_and_preserves_financial_facts(): void
    {
        $branch = Branch::factory()->create(['asab_company_id' => $this->companyA->id]);
        $managerUser = AsabUser::create([
            'name' => 'Manager Open Work',
            'email' => 'open-work@p05.test',
            'password' => Hash::make('Secret123!'),
            'status' => 'active',
            'company_id' => $this->companyA->id,
        ]);
        AsabUserRole::create([
            'user_id' => $managerUser->id,
            'role_key' => 'branch',
            'scope' => 'branch',
            'branch_ids' => [$branch->id],
        ]);
        $cuManager = CompanyUser::create([
            'company_id' => $this->companyA->id,
            'user_id' => $managerUser->id,
            'role_key' => 'branch',
            'branch_id' => $branch->id,
            'status' => 'active',
        ]);

        $mobileManager = BranchManager::factory()->create([
            'branch_id' => $branch->id,
            'email' => 'open-work@p05.test',
            'password' => Hash::make('Secret123!'),
            'is_active' => true,
            'status' => 'active',
            'is_first_login' => false,
        ]);
        AsabIdentityMap::create([
            'entity_type' => AsabIdentityMap::ENTITY_BRANCH_MANAGER,
            'dashboard_type' => 'asab_user',
            'dashboard_id' => $managerUser->id,
            'company_id' => $this->companyA->id,
            'legacy_type' => 'branch_manager',
            'legacy_id' => $mobileManager->id,
            'match_method' => 'email',
            'linked_at' => now(),
        ]);

        $cashier = Cashier::factory()->create(['branch_id' => $branch->id, 'created_by' => $mobileManager->id]);
        $shiftTemplate = Shift::factory()->create(['branch_id' => $branch->id]);
        $openShift = CashierShift::factory()->create([
            'cashier_id' => $cashier->id,
            'shift_id' => $shiftTemplate->id,
            'shift_date' => today(),
            'status' => ShiftStatus::IN_PROGRESS,
        ]);
        $handover = CashierShiftHandover::forceCreate([
            'cashier_shift_id' => $openShift->id,
            'handover_date' => today(),
            'handover_time' => now()->format('H:i:s'),
            'handover_to_id' => $mobileManager->id,
            'handover_to_type' => BranchManager::class,
            'handover_amount' => 250.00,
            'status' => 'pending',
        ]);

        $mobileToken = $mobileManager->createToken('mobile')->plainTextToken;

        // Access stop succeeds immediately despite open handover & active shift.
        $this->actingAs($this->adminA1, 'sanctum')
            ->postJson("/api/v1/company/me/users/{$cuManager->id}/toggle-status")
            ->assertOk()
            ->assertJson(['id' => $cuManager->id, 'status' => 'inactive']);

        // Mobile token is revoked and new login is blocked.
        $this->assertSame(0, $mobileManager->tokens()->count());
        $this->app['auth']->forgetGuards();
        $this->withToken($mobileToken)
            ->getJson('/api/branch-manager/cashiers')
            ->assertUnauthorized();

        // Financial records are untouched: shift still IN_PROGRESS, handover still pending under original actor.
        $this->assertSame(ShiftStatus::IN_PROGRESS, $openShift->fresh()->status);
        $this->assertSame('pending', $handover->fresh()->status);
        $this->assertSame($mobileManager->id, $handover->fresh()->handover_to_id);
        $this->assertSame('250.00', (string) $handover->fresh()->handover_amount);
    }
}
