<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabRestaurant;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyModule;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Operation;
use Modules\Branch\Models\Branch;
use Tests\TestCase;

/**
 * Package P16 (SA-07-D / 10D-T03 / 10F-R10 / CA-23 / A3-05):
 * - Enforces per-(accountant, restaurant, module) cells on OperationController reads & mutations.
 * - Preserves head/admin operations, mixed/empty legacy fixtures, and POLICY_HOLDS on missing/disabled modules.
 */
class P16ModuleEntitlementAndDistributionTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $company;
    private AsabBrand $brand;
    private AsabRestaurant $restaurantA;
    private AsabRestaurant $restaurantB;
    private Branch $branchA;
    private Branch $branchB;
    private AsabUser $admin;
    private AsabUser $companyAdmin;
    private AsabUser $accountant;
    private AsabUser $head;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = AsabCompany::create([
            'name' => 'P16 Co',
            'plan' => 'Professional',
            'status' => 'active',
        ]);
        $this->brand = AsabBrand::create([
            'company_id' => $this->company->id,
            'name' => 'P16 Brand',
            'abbr' => 'P16',
            'sub_status' => 'active',
            'status' => 'active',
        ]);
        $this->restaurantA = AsabRestaurant::create([
            'company_id' => $this->company->id,
            'brand_id' => $this->brand->id,
            'name' => 'Restaurant A',
            'status' => 'active',
        ]);
        $this->restaurantB = AsabRestaurant::create([
            'company_id' => $this->company->id,
            'brand_id' => $this->brand->id,
            'name' => 'Restaurant B',
            'status' => 'active',
        ]);
        $this->branchA = Branch::factory()->create([
            'asab_company_id' => $this->company->id,
            'asab_brand_id' => $this->brand->id,
            'asab_restaurant_id' => $this->restaurantA->id,
        ]);
        $this->branchB = Branch::factory()->create([
            'asab_company_id' => $this->company->id,
            'asab_brand_id' => $this->brand->id,
            'asab_restaurant_id' => $this->restaurantB->id,
        ]);

        $this->admin = $this->makeUser('Platform Admin', 'admin@p16.test', 'admin', 'all', null);
        $this->companyAdmin = $this->makeUser('Company Admin', 'ca@p16.test', 'company-admin', 'all', $this->company->id);
        $this->head = $this->makeUser('Head A', 'head@p16.test', 'head', 'all', $this->company->id);
        $this->accountant = $this->makeUser('Accountant A', 'acc@p16.test', 'accountant', 'brand', $this->company->id, [$this->brand->id]);
    }

    private function makeUser(
        string $name,
        string $email,
        string $role,
        string $scope,
        ?string $companyId,
        array $brandIds = []
    ): AsabUser {
        $user = AsabUser::create([
            'company_id' => $companyId,
            'name' => $name,
            'email' => $email,
            'password' => 'secret123',
            'status' => 'active',
        ]);
        AsabUserRole::create([
            'user_id' => $user->id,
            'role_key' => $role,
            'scope' => $scope,
            'brand_ids' => $brandIds ?: null,
            'module_keys' => [],
        ]);
        if ($companyId !== null) {
            CompanyUser::create([
                'company_id' => $companyId,
                'user_id' => $user->id,
                'role_key' => $role,
                'status' => 'active',
            ]);
        }

        return $user;
    }

    private function makeOp(Branch $branch, string $moduleKey): Operation
    {
        return Operation::create([
            'public_id' => 'OP-'.Str::upper(Str::random(6)),
            'company_id' => $this->company->id,
            'branch_id' => $branch->id,
            'module_key' => $moduleKey,
            'status' => Operation::STATUS_PENDING,
            'operation_date' => now()->toDateString(),
            'amount_halalas' => 10000,
            'payload' => ['source' => 'p16'],
        ]);
    }

    public function test_accountant_per_restaurant_module_cells_are_enforced_on_reads_and_writes(): void
    {
        // Admin assigns: Restaurant A -> inventory only; Restaurant B -> purchases only
        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/v1/admin/accountants/{$this->accountant->id}/modules", [
                'restaurants' => [
                    ['restaurantId' => $this->restaurantA->id, 'modules' => ['inventory']],
                    ['restaurantId' => $this->restaurantB->id, 'modules' => ['purchases']],
                ],
            ])
            ->assertOk();

        $opAInventory = $this->makeOp($this->branchA, 'inventory');
        $opAPurchases = $this->makeOp($this->branchA, 'purchases');
        $opBInventory = $this->makeOp($this->branchB, 'inventory');
        $opBPurchases = $this->makeOp($this->branchB, 'purchases');

        // 1. Index only returns permitted (branch, module) cells
        $listedIds = collect(
            $this->actingAs($this->accountant, 'sanctum')
                ->getJson('/api/v1/operations')
                ->assertOk()
                ->json('data')
        )->pluck('id')->all();

        $this->assertContains($opAInventory->id, $listedIds);
        $this->assertContains($opBPurchases->id, $listedIds);
        $this->assertNotContains($opAPurchases->id, $listedIds);
        $this->assertNotContains($opBInventory->id, $listedIds);

        // 2. Filtered by moduleKey=purchases returns only B's purchases
        $purchIds = collect(
            $this->actingAs($this->accountant, 'sanctum')
                ->getJson('/api/v1/operations?moduleKey=purchases')
                ->assertOk()
                ->json('data')
        )->pluck('id')->all();
        $this->assertSame([$opBPurchases->id], $purchIds);

        // 3. Single-op show/approve/document on forbidden cell (A purchases) denied with 404 & zero mutation
        $this->actingAs($this->accountant, 'sanctum')
            ->getJson("/api/v1/operations/{$opAPurchases->id}")
            ->assertStatus(404);

        $this->actingAs($this->accountant, 'sanctum')
            ->postJson("/api/v1/operations/{$opAPurchases->id}/approve")
            ->assertStatus(404);

        $this->actingAs($this->accountant, 'sanctum')
            ->postJson("/api/v1/operations/{$opAPurchases->id}/document")
            ->assertStatus(404);

        $this->assertSame(Operation::STATUS_PENDING, $opAPurchases->fresh()->status);

        // 4. Bulk approve fails closed if any item is outside restaurant-module cell
        $this->actingAs($this->accountant, 'sanctum')
            ->postJson('/api/v1/operations/bulk-approve', [
                'operationIds' => [$opAInventory->id, $opAPurchases->id],
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'BULK_SCOPE_FORBIDDEN');

        $this->assertSame(Operation::STATUS_PENDING, $opAInventory->fresh()->status);
        $this->assertSame(Operation::STATUS_PENDING, $opAPurchases->fresh()->status);

        // 5. Permitted cells succeed
        $this->actingAs($this->accountant, 'sanctum')
            ->postJson("/api/v1/operations/{$opAInventory->id}/approve")
            ->assertOk();
        $this->actingAs($this->accountant, 'sanctum')
            ->postJson("/api/v1/operations/{$opBPurchases->id}/document")
            ->assertOk();

        $this->assertSame(Operation::STATUS_APPROVED, $opAInventory->fresh()->status);

        // 6. Removing A's cell revokes A without revoking B's purchases
        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/v1/admin/accountants/{$this->accountant->id}/restaurants/{$this->restaurantA->id}/modules", [
                'modules' => [],
            ])
            ->assertOk();

        $this->actingAs($this->accountant, 'sanctum')
            ->getJson("/api/v1/operations/{$opAInventory->id}")
            ->assertStatus(404);
        $this->actingAs($this->accountant, 'sanctum')
            ->getJson("/api/v1/operations/{$opBPurchases->id}")
            ->assertOk();

        // 7. Scope reassignment to restaurant A only drops B immediately
        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/v1/admin/accountants/{$this->accountant->id}/assignments", [
                'restaurants' => [$this->restaurantA->id],
            ])
            ->assertOk();

        $this->actingAs($this->accountant, 'sanctum')
            ->getJson("/api/v1/operations/{$opBPurchases->id}")
            ->assertStatus(404);

        // 8. Head accountant retains full visibility across both restaurants
        $headIds = collect(
            $this->actingAs($this->head, 'sanctum')
                ->getJson('/api/v1/operations')
                ->assertOk()
                ->json('data')
        )->pluck('id')->all();
        $this->assertContains($opAPurchases->id, $headIds);
        $this->assertContains($opBInventory->id, $headIds);
    }

    public function test_company_modules_endpoint_characterizes_in_plan_disabled_and_missing_rows(): void
    {
        CompanyModule::create([
            'company_id' => $this->company->id,
            'module_key' => 'sales',
            'is_in_plan' => true,
            'is_active' => false,
        ]);
        CompanyModule::create([
            'company_id' => $this->company->id,
            'module_key' => 'assets',
            'is_in_plan' => false,
            'is_active' => false,
        ]);

        $res = $this->actingAs($this->companyAdmin, 'sanctum')
            ->getJson('/api/v1/company/me/modules')
            ->assertOk()
            ->json('data');

        $sales = collect($res)->firstWhere('moduleKey', 'sales');
        $assets = collect($res)->firstWhere('moduleKey', 'assets');
        $missing = collect($res)->firstWhere('moduleKey', 'waste');

        $this->assertTrue($sales['isInPlan']);
        $this->assertFalse($sales['isActive']);
        $this->assertFalse($assets['isInPlan']);
        $this->assertFalse($missing['isInPlan']);
        $this->assertNull($missing['id']);

        // Activating in-plan succeeds; out-of-plan returns 403 UPGRADE_REQUIRED; missing returns 404 (no invented access)
        $this->actingAs($this->companyAdmin, 'sanctum')
            ->patchJson('/api/v1/company/me/modules/sales', ['isActive' => true])
            ->assertOk()
            ->assertJsonPath('isActive', true);

        $this->actingAs($this->companyAdmin, 'sanctum')
            ->patchJson('/api/v1/company/me/modules/assets', ['isActive' => true])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'UPGRADE_REQUIRED');

        $this->actingAs($this->companyAdmin, 'sanctum')
            ->patchJson('/api/v1/company/me/modules/waste', ['isActive' => true])
            ->assertStatus(404);
    }
}
