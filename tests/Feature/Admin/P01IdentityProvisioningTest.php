<?php

namespace Tests\Feature\Admin;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabIdentityMap;
use Modules\Admin\Models\AsabRestaurant;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Plan;
use Modules\Admin\Notifications\CompanyAdminWelcomeNotification;
use Modules\Admin\Services\CompanyProvisioningService;
use Modules\Branch\Models\Branch;
use Modules\BrandOwner\Models\BrandOwner as MobileBrandOwner;
use Tests\TestCase;

class P01IdentityProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private AsabUser $admin;

    private AsabCompany $companyA;

    private AsabCompany $companyB;

    private AsabBrand $brandA;

    private Branch $branchA;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        Plan::create([
            'code' => 'basic', 'name_ar' => 'أساسية', 'name_en' => 'Basic',
            'price_monthly' => 15000, 'price_annual' => 150000,
            'max_brands' => 5, 'max_restaurants' => 5, 'max_branches' => 5, 'max_users' => 15,
            'modules_included' => ['sales'], 'status' => 'active', 'sort_order' => 1,
        ]);

        $this->admin = AsabUser::create([
            'name' => 'Sys Admin', 'email' => 'sysadmin@p01.test',
            'password' => 'secret-pass-1', 'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $this->admin->id, 'role_key' => 'admin', 'scope' => 'all']);

        $this->companyA = AsabCompany::create(['name' => 'Company A', 'plan' => 'Basic', 'status' => 'active']);
        $this->companyB = AsabCompany::create(['name' => 'Company B', 'plan' => 'Basic', 'status' => 'active']);

        $this->brandA = AsabBrand::create([
            'company_id' => $this->companyA->id, 'name' => 'Brand A', 'abbr' => 'BA',
            'sub_status' => 'active', 'status' => 'active',
        ]);
        $restA = AsabRestaurant::create([
            'brand_id' => $this->brandA->id, 'company_id' => $this->companyA->id,
            'name' => 'Rest A', 'city' => 'Riyadh', 'status' => 'active',
        ]);
        $this->branchA = Branch::factory()->create([
            'asab_restaurant_id' => $restA->id,
            'asab_brand_id' => $this->brandA->id,
            'asab_company_id' => $this->companyA->id,
            'asab_review_status' => 'approved',
            'status' => 'active',
        ]);
    }

    public function test_ca07_direct_store_provisions_active_membership_and_brand_owner_mobile(): void
    {
        $resAcc = $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/admin/users', [
            'name' => 'Acc A',
            'email' => 'acc-a@p01.test',
            'role' => 'accountant',
            'brands' => [$this->brandA->id],
            'credentialMode' => 'manual',
            'password' => 'SecretPass123!',
            'passwordConfirmation' => 'SecretPass123!',
        ]);
        $resAcc->assertCreated();
        $this->assertTrue(CompanyUser::where('user_id', $resAcc->json('id'))->where('company_id', $this->companyA->id)->where('status', 'active')->exists());

        $resBo = $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/admin/users', [
            'name' => 'Owner A',
            'email' => 'owner-a@p01.test',
            'role' => 'brand-owner',
            'companyId' => $this->companyA->id,
            'brands' => [$this->brandA->id],
            'credentialMode' => 'manual',
            'password' => 'OwnerPass123!',
            'passwordConfirmation' => 'OwnerPass123!',
        ]);
        $resBo->assertCreated();
        $boId = $resBo->json('id');
        $this->assertTrue(CompanyUser::where('user_id', $boId)->where('company_id', $this->companyA->id)->where('status', 'active')->exists());
        $mobileBo = MobileBrandOwner::where('email', 'owner-a@p01.test')->first();
        $this->assertNotNull($mobileBo);
        $this->assertTrue(Hash::check('OwnerPass123!', $mobileBo->password));
        $this->assertTrue(AsabIdentityMap::where('dashboard_id', $boId)->where('entity_type', AsabIdentityMap::ENTITY_BRAND_OWNER)->exists());
    }

    public function test_sa03b_import_is_atomic_on_error_and_provisions_valid_batch(): void
    {
        $badCsv = UploadedFile::fake()->createWithContent(
            'bad.csv',
            "name,email,role,company_id,brand_ids\nGood User,good-bad@p01.test,head,{$this->companyA->id},\n,missing@p01.test,head,{$this->companyA->id},\n"
        );
        $this->actingAs($this->admin, 'sanctum')->post('/api/v1/admin/users/import', [
            'file' => $badCsv,
        ], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertNull(AsabUser::firstWhere('email', 'good-bad@p01.test'));

        $goodCsv = UploadedFile::fake()->createWithContent(
            'good.csv',
            "name,email,role,company_id,brand_ids,branch_ids\nHead Imp,head-imp@p01.test,head,{$this->companyA->id},,\nAcc Imp,acc-imp@p01.test,accountant,,{$this->brandA->id},\nBr Imp,br-imp@p01.test,branch,{$this->companyA->id},,{$this->branchA->id}\n"
        );
        $ok = $this->actingAs($this->admin, 'sanctum')->post('/api/v1/admin/users/import', [
            'file' => $goodCsv,
            'sendLoginEmail' => false,
        ], ['Accept' => 'application/json']);
        $ok->assertOk()->assertJsonPath('imported', 3);

        foreach (['head-imp@p01.test', 'acc-imp@p01.test', 'br-imp@p01.test'] as $email) {
            $u = AsabUser::where('email', $email)->firstOrFail();
            $this->assertSame($this->companyA->id, $u->company_id);
            $this->assertTrue($u->must_change_password);
            $this->assertTrue(CompanyUser::where('user_id', $u->id)->where('company_id', $this->companyA->id)->where('status', 'active')->exists());
        }
    }

    public function test_ca34_and_sa02b_admin_email_priority_duplicate_422_and_post_commit_mail(): void
    {
        $res = $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/admin/companies', [
            'name' => 'Priority Co',
            'plan' => 'Basic',
            'contactEmail' => 'contact@priority.test',
            'adminEmail' => 'admin@priority.test',
        ]);
        $res->assertCreated()
            ->assertJsonPath('adminEmail', 'admin@priority.test')
            ->assertJsonPath('contactEmail', 'contact@priority.test');
        $this->assertNotNull(AsabUser::firstWhere('email', 'admin@priority.test'));
        $this->assertNull(AsabUser::firstWhere('email', 'contact@priority.test'));

        $dup = $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/admin/companies', [
            'name' => 'Dup Co',
            'plan' => 'Basic',
            'adminEmail' => 'admin@priority.test',
        ]);
        $dup->assertStatus(422);
        $this->assertNull(AsabCompany::firstWhere('name', 'Dup Co'));

        // SA-01-B policy hold (BD-08/15): company without adminEmail still preserves existing contract
        $noAdmin = $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/admin/companies', [
            'name' => 'NoAdmin Held Co',
            'plan' => 'Basic',
        ]);
        $noAdmin->assertCreated()->assertJsonPath('adminUserId', null);
    }

    public function test_sa02b_company_rollback_dispatches_zero_welcome_emails(): void
    {
        Notification::fake();
        // Simulate failure inside transaction after user creation -> zero welcome mail sent
        $this->mock(CompanyProvisioningService::class, function ($mock) {
            $mock->shouldReceive('createAdminUserWithWelcome')->once()->andReturnUsing(function (AsabCompany $company, string $email) {
                $u = AsabUser::create([
                    'company_id' => $company->id, 'name' => 'Temp', 'email' => $email,
                    'password' => 'SecretPass123!', 'status' => 'active',
                ]);
                return ['user' => $u, 'notification' => new CompanyAdminWelcomeNotification($company->name, 'SecretPass123!')];
            });
            $mock->shouldReceive('provisionSubscription')->once()->andThrow(new \RuntimeException('simulated failure'));
        });
        $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/admin/companies', [
            'name' => 'Rollback Mail Co',
            'plan' => 'Basic',
            'adminEmail' => 'rollback@priority.test',
        ])->assertStatus(500);
        Notification::assertNothingSent();
        $this->assertNull(AsabCompany::firstWhere('name', 'Rollback Mail Co'));
        $this->assertNull(AsabUser::firstWhere('email', 'rollback@priority.test'));
    }

    public function test_sa02a_and_sa04e_block_foreign_and_inactive_targets(): void
    {
        $foreignAcc = AsabUser::create([
            'company_id' => $this->companyB->id, 'name' => 'Foreign Acc', 'email' => 'foreign-acc@p01.test',
            'password' => 'OriginalHashPass1', 'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $foreignAcc->id, 'role_key' => 'accountant', 'scope' => 'brand']);
        CompanyUser::create(['company_id' => $this->companyB->id, 'user_id' => $foreignAcc->id, 'role_key' => 'accountant', 'status' => 'active']);

        $companyC = AsabCompany::create([
            'name' => 'Co C', 'plan' => 'Basic', 'status' => 'active',
            'admin_email' => 'foreign-acc@p01.test',
        ]);
        $this->actingAs($this->admin, 'sanctum')->postJson("/api/v1/admin/companies/{$companyC->id}/admin/reset-password")->assertStatus(404);
        $this->actingAs($this->admin, 'sanctum')->postJson("/api/v1/admin/companies/{$companyC->id}/impersonate")->assertStatus(404);

        // Inactive CompanyUser membership must also fail closed
        $companyD = AsabCompany::create(['name' => 'Co D', 'plan' => 'Basic', 'status' => 'active', 'admin_email' => 'inactive-ca@p01.test']);
        $inactiveCa = AsabUser::create([
            'company_id' => $companyD->id, 'name' => 'Inactive CA', 'email' => 'inactive-ca@p01.test',
            'password' => 'OriginalHashPass2', 'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $inactiveCa->id, 'role_key' => 'company-admin', 'scope' => 'all']);
        CompanyUser::create(['company_id' => $companyD->id, 'user_id' => $inactiveCa->id, 'role_key' => 'company-admin', 'status' => 'inactive']);
        $this->actingAs($this->admin, 'sanctum')->postJson("/api/v1/admin/companies/{$companyD->id}/admin/reset-password")->assertStatus(404);
        $this->actingAs($this->admin, 'sanctum')->postJson("/api/v1/admin/companies/{$companyD->id}/impersonate")->assertStatus(404);

        $brandX = AsabBrand::create([
            'company_id' => $this->companyA->id, 'name' => 'Brand X', 'abbr' => 'BX',
            'sub_status' => 'active', 'status' => 'active',
            'owner_user_id' => $foreignAcc->id,
            'owner_email' => 'foreign-acc@p01.test',
        ]);
        $this->actingAs($this->admin, 'sanctum')->postJson("/api/v1/admin/brands/{$brandX->id}/owner/reset-password")->assertStatus(404);
        $this->assertTrue(Hash::check('OriginalHashPass1', $foreignAcc->fresh()->password));
        $this->assertTrue(Hash::check('OriginalHashPass2', $inactiveCa->fresh()->password));
    }
}
