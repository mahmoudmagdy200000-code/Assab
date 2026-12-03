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

    public function test_aud01_brand_owner_reset_requires_brand_scope_and_no_fallback_on_bound_owner(): void
    {
        $otherBrandInA = AsabBrand::create([
            'company_id' => $this->companyA->id, 'name' => 'Brand A2', 'abbr' => 'BA2',
            'sub_status' => 'active', 'status' => 'active',
        ]);
        $scopedOwner = AsabUser::create([
            'company_id' => $this->companyA->id, 'name' => 'Scoped BO', 'email' => 'scoped-bo@p01.test',
            'password' => 'ScopedPass123!', 'status' => 'active',
        ]);
        AsabUserRole::create([
            'user_id' => $scopedOwner->id, 'role_key' => 'brand-owner', 'scope' => 'brand', 'brand_ids' => [$this->brandA->id],
        ]);
        CompanyUser::create([
            'company_id' => $this->companyA->id, 'user_id' => $scopedOwner->id, 'role_key' => 'brand-owner', 'status' => 'active',
        ]);

        // Even with matching owner_email in same company, missing otherBrandInA in brand_ids must 404
        $otherBrandInA->update(['owner_email' => 'scoped-bo@p01.test']);
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/brands/{$otherBrandInA->id}/owner/reset-password")
            ->assertStatus(404);

        // When owner_user_id is bound to an inactive user, must NOT fall back to owner_email
        $inactiveBound = AsabUser::create([
            'company_id' => $this->companyA->id, 'name' => 'Inactive Bound', 'email' => 'inactive-bound@p01.test',
            'password' => 'InactivePass1!', 'status' => 'inactive',
        ]);
        $this->brandA->update(['owner_user_id' => $inactiveBound->id, 'owner_email' => 'scoped-bo@p01.test']);
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/brands/{$this->brandA->id}/owner/reset-password")
            ->assertStatus(404);
    }

    public function test_aud02_blocks_claiming_unlinked_legacy_brand_owner_by_email_alone(): void
    {
        MobileBrandOwner::create([
            'name' => 'Legacy Unlinked',
            'email' => 'legacy-unlinked@p01.test',
            'password' => 'LegacyOriginal123!',
            'is_active' => true,
            'is_first_login' => false,
            'status' => 'active',
        ]);

        $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/admin/users', [
            'name' => 'Attempt Claim',
            'email' => 'legacy-unlinked@p01.test',
            'role' => 'brand-owner',
            'companyId' => $this->companyA->id,
            'brands' => [$this->brandA->id],
            'credentialMode' => 'manual',
            'password' => 'HijackPass123!',
            'passwordConfirmation' => 'HijackPass123!',
        ])->assertStatus(422);

        $this->assertNull(AsabUser::firstWhere('email', 'legacy-unlinked@p01.test'));
        $legacy = MobileBrandOwner::where('email', 'legacy-unlinked@p01.test')->firstOrFail();
        $this->assertTrue(Hash::check('LegacyOriginal123!', $legacy->password));
    }

    public function test_aud02_provisioning_service_blocks_conflicting_and_unverified_legacy_brand_owners(): void
    {
        $service = app(\Modules\Admin\Services\BrandOwnerProvisioningService::class);
        $identity = app(\Modules\Admin\Services\IdentityMapService::class);

        // 1. Fresh email matching a legacy mobile owner already claimed by another AsabUser -> 422
        $otherUser = AsabUser::create([
            'company_id' => $this->companyA->id, 'name' => 'Other Owner', 'email' => 'other-claimed@p01.test',
            'password' => 'OtherPass123!', 'status' => 'active',
        ]);
        $claimedMobile = MobileBrandOwner::create([
            'name' => 'Claimed Mobile', 'email' => 'claimed-mobile@p01.test',
            'password' => 'ClaimedPass123!', 'is_active' => true, 'is_first_login' => false, 'status' => 'active',
        ]);
        $identity->linkBrandOwner($otherUser->id, $claimedMobile->id, $this->companyA->id, 'other-claimed@p01.test');

        $brand1 = AsabBrand::create([
            'company_id' => $this->companyA->id, 'name' => 'Claimed Check', 'abbr' => 'CC1',
            'sub_status' => 'active', 'status' => 'active',
        ]);
        try {
            $service->provision($brand1, 'claimed-mobile@p01.test', 'Hijack Claimed');
            $this->fail('Expected AsabException for already-claimed legacy mobile owner.');
        } catch (\Modules\Admin\Exceptions\AsabException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('BRAND_OWNER_LOGIN_AMBIGUOUS', $e->errorCode);
        }
        $this->assertNull(AsabUser::firstWhere('email', 'claimed-mobile@p01.test'));

        // 2. Inactive/unverified unlinked legacy mobile owner on fresh provision -> 422
        MobileBrandOwner::create([
            'name' => 'Dormant Legacy', 'email' => 'dormant-legacy@p01.test',
            'password' => 'DormantPass123!', 'is_active' => false, 'is_first_login' => true, 'status' => 'active',
        ]);
        try {
            $service->provision($brand1, 'dormant-legacy@p01.test', 'Dormant');
            $this->fail('Expected AsabException for inactive unlinked legacy mobile owner.');
        } catch (\Modules\Admin\Exceptions\AsabException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('BRAND_OWNER_LOGIN_AMBIGUOUS', $e->errorCode);
        }
        $this->assertNull(AsabUser::firstWhere('email', 'dormant-legacy@p01.test'));

        // 3. Existing unlinked dashboard user + unlinked legacy mobile owner with same email -> 422
        AsabUser::create([
            'company_id' => $this->companyA->id, 'name' => 'Dash Unlinked', 'email' => 'both-unlinked@p01.test',
            'password' => 'DashPass123!', 'status' => 'active',
        ]);
        MobileBrandOwner::create([
            'name' => 'Mobile Unlinked', 'email' => 'both-unlinked@p01.test',
            'password' => 'MobPass123!', 'is_active' => true, 'is_first_login' => false, 'status' => 'active',
        ]);
        try {
            $service->provision($brand1, 'both-unlinked@p01.test', 'Both');
            $this->fail('Expected AsabException when unlinked dashboard and mobile accounts collide by email.');
        } catch (\Modules\Admin\Exceptions\AsabException $e) {
            $this->assertSame(422, $e->status);
            $this->assertSame('BRAND_OWNER_LOGIN_AMBIGUOUS', $e->errorCode);
        }
    }

    public function test_aud03_csv_import_enforces_restaurant_scope_and_column_mismatch_atomically(): void
    {
        $restA = AsabRestaurant::create([
            'brand_id' => $this->brandA->id, 'company_id' => $this->companyA->id, 'name' => 'Rest A AUD03', 'city' => 'Riyadh', 'status' => 'active',
        ]);
        // Column count mismatch must abort atomically with 422
        $mismatchCsv = UploadedFile::fake()->createWithContent(
            'mismatch.csv',
            "name,email,role,company_id\nValid Row,valid-mis@p01.test,head,{$this->companyA->id}\nBad Cols,bad-mis@p01.test,head\n"
        );
        $this->actingAs($this->admin, 'sanctum')->post('/api/v1/admin/users/import', [
            'file' => $mismatchCsv,
        ], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertNull(AsabUser::firstWhere('email', 'valid-mis@p01.test'));

        // Accountant with restaurant_ids must fail closed (422) like direct store()
        $accRestCsv = UploadedFile::fake()->createWithContent(
            'acc-rest.csv',
            "name,email,role,company_id,brand_ids,restaurant_ids\nAcc Rest,acc-rest@p01.test,accountant,{$this->companyA->id},{$this->brandA->id},{$restA->id}\n"
        );
        $this->actingAs($this->admin, 'sanctum')->post('/api/v1/admin/users/import', [
            'file' => $accRestCsv,
        ], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertNull(AsabUser::firstWhere('email', 'acc-rest@p01.test'));

        // Foreign company restaurant_id must fail closed (422)
        $restB = AsabRestaurant::create([
            'brand_id' => AsabBrand::create(['company_id' => $this->companyB->id, 'name' => 'Br B', 'abbr' => 'BB', 'sub_status' => 'active', 'status' => 'active'])->id,
            'company_id' => $this->companyB->id, 'name' => 'Rest B', 'city' => 'Jeddah', 'status' => 'active',
        ]);
        $foreignRestCsv = UploadedFile::fake()->createWithContent(
            'foreign-rest.csv',
            "name,email,role,company_id,restaurant_ids\nHead Foreign,head-for@p01.test,head,{$this->companyA->id},{$restB->id}\n"
        );
        $this->actingAs($this->admin, 'sanctum')->post('/api/v1/admin/users/import', [
            'file' => $foreignRestCsv,
        ], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertNull(AsabUser::firstWhere('email', 'head-for@p01.test'));

        // Valid head with company-scoped restaurant_ids succeeds (200)
        $validRestCsv = UploadedFile::fake()->createWithContent(
            'valid-rest.csv',
            "name,email,role,company_id,restaurant_ids\nHead Rest,head-rest@p01.test,head,{$this->companyA->id},{$restA->id}\n"
        );
        $this->actingAs($this->admin, 'sanctum')->post('/api/v1/admin/users/import', [
            'file' => $validRestCsv,
            'sendLoginEmail' => false,
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('imported', 1);
    }
}
