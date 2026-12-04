<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\AuditLog;
use Modules\Admin\Models\CompanyUser;
use Tests\TestCase;

class P19ImpersonationAndAuditTest extends TestCase
{
    use RefreshDatabase;

    private AsabUser $platformAdmin;
    private AsabCompany $companyA;
    private AsabCompany $companyB;
    private AsabUser $adminA;
    private AsabUser $adminB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->platformAdmin = AsabUser::create([
            'name' => 'Platform Root Admin',
            'email' => 'root-admin@asab.test',
            'password' => 'SecurePass123!',
            'status' => 'active',
            'role' => 'admin',
        ]);
        AsabUserRole::create(['user_id' => $this->platformAdmin->id, 'role_key' => 'admin']);

        $this->companyA = AsabCompany::create([
            'name' => 'Tenant Alpha',
            'contact_name' => 'Alpha Admin',
            'contact_email' => 'alpha@example.test',
            'status' => 'active',
            'plan' => 'enterprise',
        ]);

        $this->companyB = AsabCompany::create([
            'name' => 'Tenant Beta',
            'contact_name' => 'Beta Admin',
            'contact_email' => 'beta@example.test',
            'status' => 'active',
            'plan' => 'enterprise',
        ]);

        $this->adminA = AsabUser::create([
            'name' => 'Alpha Admin',
            'email' => 'alpha@example.test',
            'password' => 'SecurePass123!',
            'status' => 'active',
            'role' => 'company-admin',
            'company_id' => $this->companyA->id,
        ]);
        CompanyUser::create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->adminA->id,
            'role_key' => 'company-admin',
            'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $this->adminA->id, 'role_key' => 'company-admin']);

        $this->adminB = AsabUser::create([
            'name' => 'Beta Admin',
            'email' => 'beta@example.test',
            'password' => 'SecurePass123!',
            'status' => 'active',
            'role' => 'company-admin',
            'company_id' => $this->companyB->id,
        ]);
        CompanyUser::create([
            'company_id' => $this->companyB->id,
            'user_id' => $this->adminB->id,
            'role_key' => 'company-admin',
            'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $this->adminB->id, 'role_key' => 'company-admin']);
    }

    public function test_impersonation_attribution_privilege_guard_and_logout(): void
    {
        // 1. Unauthorized role cannot impersonate.
        $tokenA = $this->adminA->createToken('normal-a')->plainTextToken;
        $this->withToken($tokenA)
            ->postJson("/api/v1/admin/companies/{$this->companyB->id}/impersonate")
            ->assertStatus(403);
        $this->assertSame(0, AuditLog::where('action', 'impersonate')->count());

        // 2. Suspended company cannot be impersonated.
        $this->companyB->update(['status' => 'suspended']);
        $this->app['auth']->forgetGuards();
        $platformToken = $this->platformAdmin->createToken('platform-session')->plainTextToken;
        $this->withToken($platformToken)
            ->postJson("/api/v1/admin/companies/{$this->companyB->id}/impersonate")
            ->assertStatus(403);
        $this->companyB->update(['status' => 'active']);

        // 3. Platform admin impersonates Company A admin.
        $impRes = $this->withToken($platformToken)
            ->postJson("/api/v1/admin/companies/{$this->companyA->id}/impersonate");
        $impRes->assertStatus(200);
        $impToken = $impRes->json('token');
        $this->assertNotEmpty($impToken);
        $this->assertSame($this->adminA->id, $impRes->json('userId'));

        $startLog = AuditLog::where('action', 'impersonate')->firstOrFail();
        $this->assertSame($this->platformAdmin->id, $startLog->actor_user_id);
        $this->assertSame($this->adminA->id, $startLog->after['targetUserId'] ?? null);

        // 4. Subsequent mutation during impersonation records BOTH target and true impersonator.
        $this->app['auth']->forgetGuards();
        $this->withToken($impToken)
            ->patchJson('/api/v1/company/me/settings', [
                'name' => 'Tenant Alpha Updated',
                'password' => 'ShouldNeverBeLogged',
            ])
            ->assertStatus(200);

        $mutationLog = AuditLog::where('action', 'patch.company')
            ->latest('occurred_at')
            ->firstOrFail();
        $this->assertSame($this->adminA->id, $mutationLog->actor_user_id);
        $this->assertSame($this->platformAdmin->id, $mutationLog->after['impersonatorUserId'] ?? null);
        $this->assertSame($this->platformAdmin->name, $mutationLog->after['impersonatorLabel'] ?? null);
        $this->assertStringContainsString($this->platformAdmin->name, (string) $mutationLog->actor_label);
        $this->assertStringNotContainsString('ShouldNeverBeLogged', json_encode($mutationLog->toArray()));

        // 5. Privilege escalation / sensitive security actions are blocked during impersonation.
        $this->withToken($impToken)
            ->postJson('/api/v1/auth/change-password', [
                'currentPassword' => 'SecurePass123!',
                'newPassword' => 'HackedPass123!',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'IMPERSONATION_RESTRICTED');

        $this->withToken($impToken)
            ->deleteJson('/api/v1/auth/sessions/some-id')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'IMPERSONATION_RESTRICTED');

        $this->withToken($impToken)
            ->postJson('/api/v1/auth/2fa/setup', ['method' => 'totp'])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'IMPERSONATION_RESTRICTED');

        // 6. Logout revokes the impersonation token; subsequent call fails with 401.
        $this->withToken($impToken)
            ->postJson('/api/v1/auth/logout')
            ->assertStatus(204);

        $this->app['auth']->forgetGuards();
        $this->withToken($impToken)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);
    }

    public function test_audit_log_query_pagination_filters_and_export_consistency(): void
    {
        $today = now()->toDateString();

        AuditLog::create([
            'company_id' => $this->companyA->id,
            'actor_user_id' => $this->adminA->id,
            'actor_label' => 'Alpha Admin',
            'actor_role' => 'company-admin',
            'action' => 'post.users',
            'entity_type' => 'users',
            'entity_id' => 'usr-1',
            'description' => 'Created user usr-1',
            'occurred_at' => now()->subMinutes(10),
        ]);

        AuditLog::create([
            'company_id' => $this->companyA->id,
            'actor_user_id' => $this->adminA->id,
            'actor_label' => 'Alpha Admin',
            'actor_role' => 'company-admin',
            'action' => 'patch.settings',
            'entity_type' => 'settings',
            'entity_id' => 'set-1',
            'description' => 'Updated settings',
            'occurred_at' => now()->subMinutes(5),
        ]);

        AuditLog::create([
            'company_id' => $this->companyB->id,
            'actor_user_id' => $this->adminB->id,
            'actor_label' => 'Beta Admin',
            'actor_role' => 'company-admin',
            'action' => 'post.users',
            'entity_type' => 'users',
            'entity_id' => 'usr-2',
            'description' => 'Created user usr-2',
            'occurred_at' => now()->subMinutes(2),
        ]);

        $platformToken = $this->platformAdmin->createToken('platform-audit')->plainTextToken;

        // Pagination page 1 & page 2 with pageSize=2.
        $p1 = $this->withToken($platformToken)->getJson('/api/v1/admin/audit-logs?page=1&pageSize=2');
        $p1->assertStatus(200);
        $this->assertCount(2, $p1->json('data'));
        $this->assertSame(3, $p1->json('meta.total'));

        $p2 = $this->withToken($platformToken)->getJson('/api/v1/admin/audit-logs?page=2&pageSize=2');
        $p2->assertStatus(200);
        $this->assertCount(1, $p2->json('data'));

        // Filtered query: userFilter=Alpha + actionType=users + same-day dateTo.
        $filtered = $this->withToken($platformToken)
            ->getJson("/api/v1/admin/audit-logs?userFilter=Alpha&actionType=users&dateFrom={$today}&dateTo={$today}");
        $filtered->assertStatus(200);
        $this->assertCount(1, $filtered->json('data'));
        $this->assertSame('usr-1', $filtered->json('data.0.entityId'));

        // Export with the exact same filters returns only matching row in CSV.
        $exportRes = $this->withToken($platformToken)
            ->get("/api/v1/admin/audit-logs/export?format=csv&userFilter=Alpha&actionType=users&dateFrom={$today}&dateTo={$today}");
        $exportRes->assertStatus(200);
        $csv = file_get_contents($exportRes->baseResponse->getFile()->getPathname());
        $this->assertStringContainsString('usr-1', $csv);
        $this->assertStringNotContainsString('usr-2', $csv);
        $this->assertStringNotContainsString('set-1', $csv);
    }
}
