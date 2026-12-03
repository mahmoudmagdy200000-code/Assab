<?php

namespace Tests\Feature\Admin;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Plan;
use Tests\TestCase;

class CompanyInitialAdminPasswordChangeTest extends TestCase
{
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
    }
}