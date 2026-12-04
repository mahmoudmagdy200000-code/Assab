<?php

namespace Tests\Feature\Company;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabRestaurant;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanySubscription;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Operation;
use Modules\Admin\Models\Plan;
use Modules\Branch\Models\Branch;
use Modules\Shift\Models\Shift;
use Tests\TestCase;

class P12HierarchyAndArchivalIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $companyA;
    private AsabCompany $companyB;
    private Plan $proPlan;
    private Plan $basicPlan;
    private CompanySubscription $subA;
    private AsabBrand $brandA;
    private AsabRestaurant $restA;
    private Branch $branchA;
    private AsabBrand $brandB;
    private AsabRestaurant $restB;
    private AsabUser $companyAdminA;
    private AsabUser $accountantA;
    private AsabUser $platformAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->proPlan = Plan::create([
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

        $this->basicPlan = Plan::create([
            'code' => 'basic',
            'name_ar' => 'أساسي',
            'name_en' => 'Basic',
            'price_monthly' => 100,
            'price_annual' => 1000,
            'annual_discount_pct' => 10,
            'max_branches' => 5,
            'max_users' => 10,
            'max_brands' => 2,
            'max_restaurants' => 5,
            'storage_gb' => 5,
            'modules_included' => ['sales'],
            'status' => 'active',
            'sort_order' => 2,
        ]);

        $this->companyA = AsabCompany::create(['name' => 'Tenant A Co', 'plan' => 'Professional', 'status' => 'active']);
        $this->companyB = AsabCompany::create(['name' => 'Tenant B Co', 'plan' => 'Basic', 'status' => 'active']);

        $this->subA = CompanySubscription::create([
            'company_id' => $this->companyA->id,
            'plan_id' => $this->proPlan->id,
            'status' => 'active',
            'billing_cycle' => 'annual',
            'current_period_start' => now(),
            'current_period_end' => now()->addYear(),
            'start_date' => now(),
            'auto_renew' => true,
        ]);

        $this->brandA = AsabBrand::create([
            'company_id' => $this->companyA->id,
            'name' => 'Brand A',
            'abbr' => 'BA',
            'color' => '#111111',
            'status' => 'active',
        ]);
        $this->restA = AsabRestaurant::create([
            'company_id' => $this->companyA->id,
            'brand_id' => $this->brandA->id,
            'name' => 'Rest A',
            'city' => 'Riyadh',
            'status' => 'active',
        ]);
        $this->branchA = Branch::create([
            'name' => 'Branch A1',
            'location' => 'Riyadh',
            'city' => 'Riyadh',
            'status' => 'active',
            'is_active' => true,
            'asab_review_status' => 'approved',
            'asab_company_id' => $this->companyA->id,
            'asab_brand_id' => $this->brandA->id,
            'asab_restaurant_id' => $this->restA->id,
        ]);

        $this->brandB = AsabBrand::create([
            'company_id' => $this->companyB->id,
            'name' => 'Brand B',
            'abbr' => 'BB',
            'color' => '#222222',
            'status' => 'active',
        ]);
        $this->restB = AsabRestaurant::create([
            'company_id' => $this->companyB->id,
            'brand_id' => $this->brandB->id,
            'name' => 'Rest B',
            'city' => 'Jeddah',
            'status' => 'active',
        ]);

        $this->companyAdminA = AsabUser::create([
            'company_id' => $this->companyA->id,
            'name' => 'Admin A',
            'email' => 'admin-a@p12.invalid',
            'password' => 'secret-password',
            'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $this->companyAdminA->id, 'role_key' => 'company-admin', 'scope' => 'all']);
        CompanyUser::create(['company_id' => $this->companyA->id, 'user_id' => $this->companyAdminA->id, 'status' => 'active', 'role_key' => 'company-admin']);

        $this->accountantA = AsabUser::create([
            'company_id' => $this->companyA->id,
            'name' => 'Acc A',
            'email' => 'acc-a@p12.invalid',
            'password' => 'secret-password',
            'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $this->accountantA->id, 'role_key' => 'accountant', 'scope' => 'brand', 'brand_ids' => [$this->brandA->id]]);
        CompanyUser::create(['company_id' => $this->companyA->id, 'user_id' => $this->accountantA->id, 'status' => 'active', 'role_key' => 'accountant', 'brand_id' => $this->brandA->id]);

        $this->platformAdmin = AsabUser::create([
            'company_id' => null,
            'name' => 'Platform Admin',
            'email' => 'platform@p12.invalid',
            'password' => 'secret-password',
            'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $this->platformAdmin->id, 'role_key' => 'admin', 'scope' => 'all']);
    }

    public function test_reonboarding_existing_paid_tenant_is_rejected_without_duplicate_brands_or_subscription_overwrite(): void
    {
        $brandCountBefore = AsabBrand::where('company_id', $this->companyA->id)->count();

        $res = $this->actingAs($this->companyAdminA, 'sanctum')
            ->postJson('/api/v1/company/onboard', [
                'legalName' => 'Hijacked Name',
                'primaryCity' => 'Dammam',
                'contactEmail' => 'hijack@p12.invalid',
                'initialBrands' => [
                    ['name' => 'Shadow Brand', 'abbr' => 'SB', 'color' => '#FF0000'],
                ],
                'selectedPlanCode' => 'basic',
                'billingCycle' => 'monthly',
            ]);

        $res->assertStatus(409);
        $res->assertJsonPath('error.code', 'ALREADY_ONBOARDED');

        $this->assertEquals($brandCountBefore, AsabBrand::where('company_id', $this->companyA->id)->count());
        $this->assertFalse(AsabBrand::where('name', 'Shadow Brand')->exists());

        $subFresh = $this->subA->fresh();
        $this->assertEquals('active', $subFresh->status);
        $this->assertEquals($this->proPlan->id, $subFresh->plan_id);
        $this->assertEquals('annual', $subFresh->billing_cycle);
        $this->assertEquals('Tenant A Co', $this->companyA->fresh()->name);
    }

    public function test_non_company_admin_cannot_call_company_onboard(): void
    {
        $res = $this->actingAs($this->accountantA, 'sanctum')
            ->postJson('/api/v1/company/onboard', [
                'legalName' => 'Test',
                'primaryCity' => 'Riyadh',
                'contactEmail' => 'test@p12.invalid',
                'selectedPlanCode' => 'basic',
                'billingCycle' => 'monthly',
            ]);

        $res->assertStatus(403);
    }

    public function test_branch_with_shift_or_settled_operation_cannot_be_deleted_via_company_or_admin_endpoints(): void
    {
        Shift::create([
            'branch_id' => $this->branchA->id,
            'name' => 'Morning Shift',
            'start_time' => '08:00:00',
            'end_time' => '16:00:00',
            'is_active' => true,
        ]);

        Operation::create([
            'public_id' => 'OP-P12-001',
            'company_id' => $this->companyA->id,
            'brand_id' => $this->brandA->id,
            'branch_id' => $this->branchA->id,
            'module_key' => 'sales',
            'title' => 'Posted Sale',
            'amount' => 12500,
            'status' => Operation::STATUS_APPROVED,
            'operation_date' => now()->toDateString(),
            'created_by_id' => $this->companyAdminA->id,
        ]);

        $resCompany = $this->actingAs($this->companyAdminA, 'sanctum')
            ->deleteJson("/api/v1/company/me/branches/{$this->branchA->id}");
        $resCompany->assertStatus(409);

        $resAdmin = $this->actingAs($this->platformAdmin, 'sanctum')
            ->deleteJson("/api/v1/admin/branches/{$this->branchA->id}");
        $resAdmin->assertStatus(409);
        $resAdmin->assertJsonPath('error.code', 'BRANCH_HAS_HISTORY');

        $this->assertNotNull(Branch::find($this->branchA->id));
        $this->assertEquals(1, Shift::where('branch_id', $this->branchA->id)->count());
        $this->assertEquals(12500, (int) Operation::where('branch_id', $this->branchA->id)->sum('amount'));
    }

    public function test_brand_and_restaurant_with_dependents_cannot_be_deleted_via_admin_or_company_endpoints(): void
    {
        $this->actingAs($this->platformAdmin, 'sanctum')
            ->deleteJson("/api/v1/admin/brands/{$this->brandA->id}")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'BRAND_HAS_DEPENDENTS');

        $this->actingAs($this->platformAdmin, 'sanctum')
            ->deleteJson("/api/v1/admin/restaurants/{$this->restA->id}")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'RESTAURANT_HAS_BRANCHES');

        $this->assertNotNull(AsabBrand::find($this->brandA->id));
        $this->assertNotNull(AsabRestaurant::find($this->restA->id));
    }

    public function test_admin_branch_update_rejects_cross_company_restaurant_reassignment(): void
    {
        $res = $this->actingAs($this->platformAdmin, 'sanctum')
            ->patchJson("/api/v1/admin/branches/{$this->branchA->id}", [
                'restaurantId' => $this->restB->id,
            ]);

        $res->assertStatus(409);
        $res->assertJsonPath('error.code', 'CROSS_COMPANY_REASSIGNMENT_FORBIDDEN');

        $fresh = $this->branchA->fresh();
        $this->assertEquals($this->companyA->id, $fresh->asab_company_id);
        $this->assertEquals($this->brandA->id, $fresh->asab_brand_id);
        $this->assertEquals($this->restA->id, $fresh->asab_restaurant_id);
    }
}
