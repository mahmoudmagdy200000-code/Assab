<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanySettings;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Plan;
use Tests\TestCase;

/**
 * Package P22 (A3-07-A / SA-01-A / 10F-19):
 * - Company creation initializes CompanySettings without merging distinct company/admin fields.
 * - Legacy companies without CompanySettings hydrate initial profile from AsabCompany on GET /company/me/settings.
 * - Logo upload before settings initialization persists logo_url instead of updating 0 rows.
 */
class P22CompanyProfileAndSettingsTest extends TestCase
{
    use RefreshDatabase;

    private AsabUser $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Plan::create([
            'code' => 'basic',
            'name_ar' => 'أساسي',
            'name_en' => 'Basic',
            'price_monthly' => 29900,
            'price_annual' => 299000,
            'max_branches' => 3,
            'max_users' => 10,
            'modules_included' => ['sales', 'expenses'],
            'status' => 'active',
        ]);

        $this->admin = AsabUser::create([
            'company_id' => null,
            'name' => 'Platform Admin',
            'email' => 'admin@p22.test',
            'password' => 'secret123',
            'status' => 'active',
        ]);
        AsabUserRole::create([
            'user_id' => $this->admin->id,
            'role_key' => 'admin',
            'scope' => 'all',
        ]);
    }

    public function test_company_creation_initializes_company_settings_and_preserves_distinct_fields(): void
    {
        $res = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/companies', [
                'name' => 'شركة الأصالة',
                'contactName' => 'خالد',
                'contactEmail' => 'contact@asala.test',
                'contactPhone' => '0501112233',
                'city' => 'الرياض',
                'plan' => 'Basic',
                'adminEmail' => 'admin@asala.test',
            ])
            ->assertStatus(201);

        $companyId = $res->json('id');
        $company = AsabCompany::findOrFail($companyId);
        $this->assertSame('contact@asala.test', $company->contact_email);
        $this->assertSame('admin@asala.test', $company->admin_email);

        $settings = CompanySettings::where('company_id', $companyId)->first();
        $this->assertNotNull($settings);
        $this->assertSame('شركة الأصالة', $settings->legal_name);
        $this->assertSame('شركة الأصالة', $settings->display_name);
        $this->assertSame('الرياض', $settings->primary_city);
        $this->assertSame('contact@asala.test', $settings->email);
        $this->assertSame('0501112233', $settings->phone);

        // Company admin (after completing first-login password change) can read and update distinct legalName vs displayName
        $ca = AsabUser::findOrFail($res->json('adminUserId'));
        $ca->update(['must_change_password' => false]);
        $this->actingAs($ca, 'sanctum')
            ->putJson('/api/v1/company/me/settings', [
                'name' => 'شركة الأصالة المحدودة',
                'displayName' => 'مطاعم الأصالة',
                'city' => 'جدة',
            ])
            ->assertOk()
            ->assertJsonPath('legalName', 'شركة الأصالة المحدودة')
            ->assertJsonPath('displayName', 'مطاعم الأصالة')
            ->assertJsonPath('city', 'جدة');

        // System admin endpoints remain denied to company-admin
        $this->actingAs($ca, 'sanctum')
            ->getJson('/api/v1/admin/companies')
            ->assertStatus(403);
    }

    public function test_legacy_company_hydrates_settings_and_logo_upload_persists_without_prior_row(): void
    {
        Storage::fake('public');

        $company = AsabCompany::create([
            'name' => 'Legacy Co',
            'contact_email' => 'legacy-contact@p22.test',
            'contact_phone' => '0509998877',
            'city' => 'الدمام',
            'plan' => 'Basic',
            'status' => 'active',
        ]);
        $ca = AsabUser::create([
            'company_id' => $company->id,
            'name' => 'Legacy CA',
            'email' => 'legacy-ca@p22.test',
            'password' => 'secret123',
            'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $ca->id, 'role_key' => 'company-admin', 'scope' => 'all']);
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $ca->id, 'role_key' => 'company-admin', 'status' => 'active']);

        $this->assertNull(CompanySettings::where('company_id', $company->id)->first());

        // Upload logo BEFORE GET/PUT settings -> must create row and persist logo_url
        $file = UploadedFile::fake()->image('logo.png', 100, 100);
        $uploadRes = $this->actingAs($ca, 'sanctum')
            ->post('/api/v1/company/me/settings/logo', ['file' => $file])
            ->assertOk();

        $logoUrl = $uploadRes->json('logoUrl');
        $this->assertNotEmpty($logoUrl);

        $this->actingAs($ca, 'sanctum')
            ->getJson('/api/v1/company/me/settings')
            ->assertOk()
            ->assertJsonPath('logoUrl', $logoUrl);

        // Fresh legacy company with no row at all hydrates legalName/city/email from AsabCompany
        $company2 = AsabCompany::create([
            'name' => 'Legacy Co 2',
            'contact_email' => 'c2@p22.test',
            'contact_phone' => '0501234567',
            'city' => 'مكة',
            'plan' => 'Basic',
            'status' => 'active',
        ]);
        $ca2 = AsabUser::create([
            'company_id' => $company2->id,
            'name' => 'Legacy CA 2',
            'email' => 'ca2@p22.test',
            'password' => 'secret123',
            'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $ca2->id, 'role_key' => 'company-admin', 'scope' => 'all']);
        CompanyUser::create(['company_id' => $company2->id, 'user_id' => $ca2->id, 'role_key' => 'company-admin', 'status' => 'active']);

        $this->actingAs($ca2, 'sanctum')
            ->getJson('/api/v1/company/me/settings')
            ->assertOk()
            ->assertJsonPath('legalName', 'Legacy Co 2')
            ->assertJsonPath('displayName', 'Legacy Co 2')
            ->assertJsonPath('city', 'مكة')
            ->assertJsonPath('email', 'c2@p22.test');
    }
}
