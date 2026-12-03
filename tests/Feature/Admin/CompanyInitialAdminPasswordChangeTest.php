<?php

namespace Tests\Feature\Admin;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Plan;
use Modules\Admin\Notifications\CompanyAdminWelcomeNotification;
use Tests\TestCase;

class CompanyInitialAdminPasswordChangeTest extends TestCase
{
    use RefreshDatabase;

    private AsabUser $systemAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        Notification::fake();

        Plan::create([
            'code' => 'basic', 'name_ar' => 'أساسية', 'name_en' => 'Basic',
            'price_monthly' => 15000, 'price_annual' => 150000,
            'max_brands' => 5, 'max_restaurants' => 5, 'max_branches' => 5, 'max_users' => 15,
            'modules_included' => ['sales'], 'status' => 'active', 'sort_order' => 1,
        ]);

        $this->systemAdmin = AsabUser::create([
            'name' => 'P01 Test System Admin', 'email' => 'system-admin@p01-first-admin.test',
            'password' => 'SyntheticAdminPass1!', 'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $this->systemAdmin->id, 'role_key' => 'admin', 'scope' => 'all']);
    }

    protected function tearDown(): void
    {
        try {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_ca01_initial_company_admin_must_change_password(): void
    {
        $email = 'first-admin@p01.test';
        $response = $this->actingAs($this->systemAdmin, 'sanctum')->postJson('/api/v1/admin/companies', [
            'name' => 'First Admin Co',
            'plan' => 'Basic',
            'adminEmail' => $email,
        ]);

        $response->assertCreated();

        $initialAdmin = AsabUser::where('email', $email)->firstOrFail();
        $this->actingAs($initialAdmin, 'sanctum')->getJson('/api/v1/admin/users')
            ->assertForbidden()
            ->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');
        $this->assertTrue($initialAdmin->must_change_password);
        $this->assertTrue(CompanyUser::where('company_id', $initialAdmin->company_id)
            ->where('user_id', $initialAdmin->id)
            ->where('status', 'active')
            ->exists());

        $welcome = Notification::sent($initialAdmin, CompanyAdminWelcomeNotification::class)->first();
        $this->assertNotNull($welcome, 'The approved welcome notification must carry the one-time credential.');
        $password = (new \ReflectionProperty(CompanyAdminWelcomeNotification::class, 'oneTimePassword'))
            ->getValue($welcome);

        $login = $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => $password])
            ->assertOk();
        $temporaryAccess = $login->json('accessToken');
        $this->assertNotEmpty($temporaryAccess);

        $this->withToken($temporaryAccess)->getJson('/api/v1/company/me/dashboard')
            ->assertForbidden()
            ->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');

        $this->withToken($temporaryAccess)->postJson('/api/v1/auth/change-password', [
            'currentPassword' => $password,
            'newPassword' => 'First-Admin-Chosen-Pass-47!',
        ])->assertNoContent();

        $this->assertFalse((bool) $initialAdmin->fresh()->must_change_password);

        $freshLogin = $this->postJson('/api/v1/auth/login', [
            'email' => $email,
            'password' => 'First-Admin-Chosen-Pass-47!',
        ])->assertOk();
        $this->withToken($freshLogin->json('accessToken'))->getJson('/api/v1/company/me/dashboard')
            ->assertOk();
    }
}
