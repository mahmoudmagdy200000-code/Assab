<?php

namespace Tests\Feature\Admin;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\AuditLog;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\PermissionMatrixEntry;
use Modules\Admin\Models\PermissionSnapshot;
use Modules\Admin\Services\PermissionResolver;
use Tests\TestCase;

class P04AdminBoundaryAndMatrixTest extends TestCase
{
    use RefreshDatabase;

    private AsabUser $globalAdmin;

    private AsabUser $scopedAdmin;

    private AsabCompany $companyA;

    private AsabCompany $companyB;

    private AsabCompany $companyC;

    private AsabBrand $brandA;

    private AsabBrand $brandB;

    private AsabBrand $brandC;

    private AsabUser $companyAdminA;

    private AsabUser $companyAdminC;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $this->globalAdmin = AsabUser::create([
            'name' => 'Global SysAdmin',
            'email' => 'global-admin@p04.test',
            'password' => 'SecretPass123!',
            'status' => 'active',
        ]);
        AsabUserRole::create([
            'user_id' => $this->globalAdmin->id,
            'role_key' => 'admin',
            'scope' => 'all',
        ]);

        $this->companyA = AsabCompany::create(['name' => 'Company A', 'plan' => 'Basic', 'status' => 'active']);
        $this->companyB = AsabCompany::create(['name' => 'Company B', 'plan' => 'Basic', 'status' => 'active']);
        $this->companyC = AsabCompany::create(['name' => 'Company C', 'plan' => 'Basic', 'status' => 'active']);

        $this->brandA = AsabBrand::create([
            'company_id' => $this->companyA->id, 'name' => 'Brand A', 'abbr' => 'BA',
            'sub_status' => 'active', 'status' => 'active',
        ]);
        $this->brandB = AsabBrand::create([
            'company_id' => $this->companyB->id, 'name' => 'Brand B', 'abbr' => 'BB',
            'sub_status' => 'active', 'status' => 'active',
        ]);
        $this->brandC = AsabBrand::create([
            'company_id' => $this->companyC->id, 'name' => 'Brand C', 'abbr' => 'BC',
            'sub_status' => 'active', 'status' => 'active',
        ]);

        $this->scopedAdmin = AsabUser::create([
            'company_id' => $this->companyA->id,
            'name' => 'Scoped Admin AB',
            'email' => 'scoped-ab@p04.test',
            'password' => 'SecretPass123!',
            'status' => 'active',
        ]);
        AsabUserRole::create([
            'user_id' => $this->scopedAdmin->id,
            'role_key' => 'admin',
            'scope' => 'brand',
            'brand_ids' => [$this->brandA->id, $this->brandB->id],
        ]);
        CompanyUser::create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->scopedAdmin->id,
            'role_key' => 'admin',
            'status' => 'active',
        ]);

        $this->companyAdminA = AsabUser::create([
            'company_id' => $this->companyA->id,
            'name' => 'Admin A',
            'email' => 'admin-a@p04.test',
            'password' => 'InitialPassA1!',
            'status' => 'active',
        ]);
        AsabUserRole::create([
            'user_id' => $this->companyAdminA->id,
            'role_key' => 'company-admin',
            'scope' => 'all',
        ]);
        CompanyUser::create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->companyAdminA->id,
            'role_key' => 'company-admin',
            'status' => 'active',
        ]);

        $this->companyAdminC = AsabUser::create([
            'company_id' => $this->companyC->id,
            'name' => 'Admin C',
            'email' => 'admin-c@p04.test',
            'password' => 'InitialPassC1!',
            'status' => 'active',
        ]);
        AsabUserRole::create([
            'user_id' => $this->companyAdminC->id,
            'role_key' => 'company-admin',
            'scope' => 'all',
        ]);
        CompanyUser::create([
            'company_id' => $this->companyC->id,
            'user_id' => $this->companyAdminC->id,
            'role_key' => 'company-admin',
            'status' => 'active',
        ]);
    }

    public function test_p04_r01_scoped_admin_cannot_mutate_or_read_global_permission_matrix_history(): void
    {
        PermissionMatrixEntry::create([
            'company_id' => null,
            'role_key' => 'accountant',
            'module' => 'sales',
            'permission' => 'review',
            'updated_by_id' => $this->globalAdmin->id,
        ]);
        PermissionMatrixEntry::create([
            'company_id' => $this->companyC->id,
            'role_key' => 'accountant',
            'module' => 'sales',
            'permission' => 'approve',
            'updated_by_id' => $this->globalAdmin->id,
        ]);

        $snap = PermissionSnapshot::create([
            'company_id' => null,
            'saved_by_id' => $this->globalAdmin->id,
            'saved_by_name' => $this->globalAdmin->name,
            'snapshot' => [
                'matrix' => [['module' => 'sales', 'perms' => ['review', 'none', 'none', 'none', 'none', 'none']]],
                'roles' => ['accountant', 'head', 'branch', 'procurement', 'supplier', 'admin'],
                'legend' => [],
            ],
            'changes_count' => 1,
            'summary_ar' => 'Initial',
            'created_at' => now(),
        ]);

        $this->actingAs($this->scopedAdmin, 'sanctum')
            ->patchJson('/api/v1/admin/permissions/cell', [
                'module' => 'sales',
                'roleKey' => 'accountant',
                'permission' => 'final',
            ])->assertStatus(403);

        $this->actingAs($this->scopedAdmin, 'sanctum')
            ->putJson('/api/v1/admin/permissions', [
                'matrix' => [['module' => 'sales', 'perms' => ['final', 'none', 'none', 'none', 'none', 'none']]],
            ])->assertStatus(403);

        $this->actingAs($this->scopedAdmin, 'sanctum')
            ->postJson('/api/v1/admin/permissions/clone', [
                'fromRole' => 'admin',
                'toRole' => 'accountant',
            ])->assertStatus(403);

        $this->actingAs($this->scopedAdmin, 'sanctum')
            ->postJson("/api/v1/admin/permissions/history/{$snap->id}/restore")
            ->assertStatus(403);

        $this->actingAs($this->scopedAdmin, 'sanctum')
            ->getJson('/api/v1/admin/permissions/history')
            ->assertStatus(403);

        $this->actingAs($this->scopedAdmin, 'sanctum')
            ->getJson("/api/v1/admin/permissions/history/{$snap->id}")
            ->assertStatus(403);

        $this->assertSame('review', PermissionMatrixEntry::whereNull('company_id')->where('role_key', 'accountant')->where('module', 'sales')->value('permission'));
        $this->assertSame('approve', PermissionMatrixEntry::where('company_id', $this->companyC->id)->where('role_key', 'accountant')->where('module', 'sales')->value('permission'));
        $this->assertSame(1, PermissionSnapshot::count());
    }

    public function test_p04_r01_global_admin_bulk_validation_snapshots_and_exact_restore(): void
    {
        // Reject invalid permission values in bulk replace without creating a snapshot or mutating entries.
        $this->actingAs($this->globalAdmin, 'sanctum')
            ->putJson('/api/v1/admin/permissions', [
                'matrix' => [
                    ['module' => 'sales', 'perms' => ['invalid_perm', 'none', 'none', 'none', 'none', 'none']],
                ],
            ])->assertStatus(422);
        $this->assertSame(0, PermissionSnapshot::count());

        // Valid replace creates snapshot #1
        $this->actingAs($this->globalAdmin, 'sanctum')
            ->putJson('/api/v1/admin/permissions', [
                'matrix' => [
                    ['module' => 'sales', 'perms' => ['view', 'submit', 'none', 'none', 'none', 'final']],
                ],
            ])->assertStatus(200);
        $this->assertSame(1, PermissionSnapshot::count());
        $snap1 = PermissionSnapshot::firstOrFail();

        // updateCell creates snapshot #2 and adds a new module
        $this->actingAs($this->globalAdmin, 'sanctum')
            ->patchJson('/api/v1/admin/permissions/cell', [
                'module' => 'purchases',
                'roleKey' => 'accountant',
                'permission' => 'approve',
            ])->assertStatus(200);
        $this->assertSame(2, PermissionSnapshot::count());

        // clone creates snapshot #3
        $this->actingAs($this->globalAdmin, 'sanctum')
            ->postJson('/api/v1/admin/permissions/clone', [
                'fromRole' => 'admin',
                'toRole' => 'head',
            ])->assertStatus(200);
        $this->assertSame(3, PermissionSnapshot::count());
        $this->assertSame('final', PermissionMatrixEntry::whereNull('company_id')->where('role_key', 'head')->where('module', 'sales')->value('permission'));

        // History list & show work for global admin
        $this->actingAs($this->globalAdmin, 'sanctum')
            ->getJson('/api/v1/admin/permissions/history')
            ->assertStatus(200)
            ->assertJsonCount(3, 'data');
        $this->actingAs($this->globalAdmin, 'sanctum')
            ->getJson("/api/v1/admin/permissions/history/{$snap1->id}")
            ->assertStatus(200)
            ->assertJsonPath('matrix.0.module', 'sales');

        // Restore snapshot #1 must remove the later-added 'purchases' module and revert 'head' on 'sales' to 'submit'
        $this->actingAs($this->globalAdmin, 'sanctum')
            ->postJson("/api/v1/admin/permissions/history/{$snap1->id}/restore")
            ->assertStatus(200);

        $this->assertSame(4, PermissionSnapshot::count());
        $this->assertFalse(PermissionMatrixEntry::whereNull('company_id')->where('module', 'purchases')->exists());
        $this->assertSame('submit', PermissionMatrixEntry::whereNull('company_id')->where('role_key', 'head')->where('module', 'sales')->value('permission'));
        $this->assertTrue(AuditLog::where('actor_user_id', $this->globalAdmin->id)->where('action', 'permissions')->exists());
    }

    public function test_p04_r02_characterize_permission_resolver_strongest_grant_and_no_deny_override(): void
    {
        $multiRoleUser = AsabUser::create([
            'company_id' => $this->companyA->id,
            'name' => 'Multi Role User',
            'email' => 'multi-role@p04.test',
            'password' => 'SecretPass123!',
            'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $multiRoleUser->id, 'role_key' => 'accountant', 'scope' => 'all']);
        AsabUserRole::create(['user_id' => $multiRoleUser->id, 'role_key' => 'head', 'scope' => 'all']);

        // Platform grants: accountant=approve on sales, head=view on sales
        PermissionMatrixEntry::create(['company_id' => null, 'role_key' => 'accountant', 'module' => 'sales', 'permission' => 'approve']);
        PermissionMatrixEntry::create(['company_id' => null, 'role_key' => 'head', 'module' => 'sales', 'permission' => 'view']);
        // Company override sets accountant=none on sales — max-rank resolver preserves strongest grant ('approve')
        PermissionMatrixEntry::create(['company_id' => $this->companyA->id, 'role_key' => 'accountant', 'module' => 'sales', 'permission' => 'none']);
        // Platform none + company submit -> submit
        PermissionMatrixEntry::create(['company_id' => null, 'role_key' => 'accountant', 'module' => 'expenses', 'permission' => 'none']);
        PermissionMatrixEntry::create(['company_id' => $this->companyA->id, 'role_key' => 'accountant', 'module' => 'expenses', 'permission' => 'submit']);

        $resolved = app(PermissionResolver::class)->forUser($multiRoleUser);

        $this->assertSame('approve', $resolved['sales']);
        $this->assertSame('submit', $resolved['expenses']);
    }

    public function test_p04_r03_scoped_admin_isolated_to_assigned_companies_and_audit_logs(): void
    {
        $logA = AuditLog::create([
            'company_id' => $this->companyA->id,
            'actor_user_id' => $this->companyAdminA->id,
            'actor_label' => 'Admin A',
            'actor_role' => 'company-admin',
            'action' => 'post.operations',
            'entity_type' => 'operations',
            'description' => 'LOG_COMPANY_A_ONLY',
            'occurred_at' => now(),
        ]);
        $logB = AuditLog::create([
            'company_id' => $this->companyB->id,
            'actor_user_id' => $this->scopedAdmin->id,
            'actor_label' => 'Scoped Admin AB',
            'actor_role' => 'admin',
            'action' => 'patch.companies',
            'entity_type' => 'companies',
            'description' => 'LOG_COMPANY_B_ONLY',
            'occurred_at' => now(),
        ]);
        $logC = AuditLog::create([
            'company_id' => $this->companyC->id,
            'actor_user_id' => $this->companyAdminC->id,
            'actor_label' => 'Admin C',
            'actor_role' => 'company-admin',
            'action' => 'post.operations',
            'entity_type' => 'operations',
            'description' => 'LOG_COMPANY_C_SECRET',
            'occurred_at' => now(),
        ]);
        $logGlobal = AuditLog::create([
            'company_id' => null,
            'actor_user_id' => $this->globalAdmin->id,
            'actor_label' => 'Global SysAdmin',
            'actor_role' => 'admin',
            'action' => 'put.permissions',
            'entity_type' => 'permissions',
            'description' => 'LOG_GLOBAL_SECRET',
            'occurred_at' => now(),
        ]);

        // Companies index: A and B visible, C excluded
        $indexRes = $this->actingAs($this->scopedAdmin, 'sanctum')->getJson('/api/v1/admin/companies');
        $indexRes->assertStatus(200);
        $ids = collect($indexRes->json('data'))->pluck('id')->all();
        $this->assertContains($this->companyA->id, $ids);
        $this->assertContains($this->companyB->id, $ids);
        $this->assertNotContains($this->companyC->id, $ids);

        // Show A & B allowed, C denied
        $this->actingAs($this->scopedAdmin, 'sanctum')->getJson("/api/v1/admin/companies/{$this->companyA->id}")->assertStatus(200);
        $this->actingAs($this->scopedAdmin, 'sanctum')->getJson("/api/v1/admin/companies/{$this->companyB->id}")->assertStatus(200);
        $this->actingAs($this->scopedAdmin, 'sanctum')->getJson("/api/v1/admin/companies/{$this->companyC->id}")->assertStatus(403);

        // Creating new company is global-only
        $this->actingAs($this->scopedAdmin, 'sanctum')->postJson('/api/v1/admin/companies', [
            'name' => 'Unauthorized Co',
            'plan' => 'Basic',
        ])->assertStatus(403);

        // Mutations on foreign Company C are denied without side effects
        $this->actingAs($this->scopedAdmin, 'sanctum')->patchJson("/api/v1/admin/companies/{$this->companyC->id}", ['name' => 'Hacked C'])->assertStatus(403);
        $this->actingAs($this->scopedAdmin, 'sanctum')->postJson("/api/v1/admin/companies/{$this->companyC->id}/suspend")->assertStatus(403);
        $this->actingAs($this->scopedAdmin, 'sanctum')->postJson("/api/v1/admin/companies/{$this->companyC->id}/admin/reset-password", ['notify' => false])->assertStatus(403);
        $this->actingAs($this->scopedAdmin, 'sanctum')->postJson("/api/v1/admin/companies/{$this->companyC->id}/impersonate")->assertStatus(403);
        $this->actingAs($this->scopedAdmin, 'sanctum')->deleteJson("/api/v1/admin/companies/{$this->companyC->id}")->assertStatus(403);

        $this->companyC->refresh();
        $this->companyAdminC->refresh();
        $this->assertSame('Company C', $this->companyC->name);
        $this->assertSame('active', $this->companyC->status);
        $this->assertTrue(Hash::check('InitialPassC1!', $this->companyAdminC->password));

        // Reset password on assigned Company A succeeds and records audit actor
        $this->actingAs($this->scopedAdmin, 'sanctum')
            ->postJson("/api/v1/admin/companies/{$this->companyA->id}/admin/reset-password", ['notify' => false])
            ->assertStatus(200)
            ->assertJsonPath('ok', true);
        $this->companyAdminA->refresh();
        $this->assertFalse(Hash::check('InitialPassA1!', $this->companyAdminA->password));
        $this->assertTrue(AuditLog::where('actor_user_id', $this->scopedAdmin->id)->where('entity_type', 'companies')->exists());

        // Audit logs index, show, and export are scoped to A & B
        $auditIndex = $this->actingAs($this->scopedAdmin, 'sanctum')->getJson('/api/v1/admin/audit-logs');
        $auditIndex->assertStatus(200);
        $auditIds = collect($auditIndex->json('data'))->pluck('id')->all();
        $this->assertContains($logA->id, $auditIds);
        $this->assertContains($logB->id, $auditIds);
        $this->assertNotContains($logC->id, $auditIds);
        $this->assertNotContains($logGlobal->id, $auditIds);

        $this->actingAs($this->scopedAdmin, 'sanctum')->getJson("/api/v1/admin/audit-logs/{$logA->id}")->assertStatus(200);
        $this->actingAs($this->scopedAdmin, 'sanctum')->getJson("/api/v1/admin/audit-logs/{$logC->id}")->assertStatus(403);
        $this->actingAs($this->scopedAdmin, 'sanctum')->getJson("/api/v1/admin/audit-logs/{$logGlobal->id}")->assertStatus(403);

        $exportRes = $this->actingAs($this->scopedAdmin, 'sanctum')->get('/api/v1/admin/audit-logs/export?format=csv');
        $exportRes->assertStatus(200);
        $csv = file_get_contents($exportRes->baseResponse->getFile()->getPathname()) ?: '';
        $this->assertStringContainsString('LOG_COMPANY_A_ONLY', $csv);
        $this->assertStringContainsString('LOG_COMPANY_B_ONLY', $csv);
        $this->assertStringNotContainsString('LOG_COMPANY_C_SECRET', $csv);
        $this->assertStringNotContainsString('LOG_GLOBAL_SECRET', $csv);

        // Global admin positive control: sees A, B, C and all audit logs
        $globalCompanies = $this->actingAs($this->globalAdmin, 'sanctum')->getJson('/api/v1/admin/companies')->assertStatus(200);
        $globalIds = collect($globalCompanies->json('data'))->pluck('id')->all();
        $this->assertContains($this->companyC->id, $globalIds);
        $this->actingAs($this->globalAdmin, 'sanctum')->getJson("/api/v1/admin/audit-logs/{$logC->id}")->assertStatus(200);
    }
}
