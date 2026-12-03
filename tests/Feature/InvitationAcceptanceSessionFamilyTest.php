<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Admin\Models\AdminSession;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\CompanyInvitation;
use Modules\Admin\Models\CompanyUser;
use Tests\TestCase;

class InvitationAcceptanceSessionFamilyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['admin.session_families_enabled' => true]);
    }

    public function test_acceptance_atomically_consumes_invitation_and_issues_a_revocable_session_family(): void
    {
        $company = AsabCompany::create(['name' => 'Invite Acceptance Co', 'plan' => 'Professional', 'status' => 'active']);
        $invitation = CompanyInvitation::create([
            'company_id' => $company->id,
            'email' => 'invite-family@x.test',
            'role_key' => 'head',
            'token' => Str::random(64),
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
            'created_at' => now(),
        ]);

        $accepted = $this->postJson('/api/v1/company/invitations/accept', [
            'token' => $invitation->token,
            'name' => 'Invited Head',
            'password' => 'synthetic-password-2026',
        ])->assertOk();

        $accessSecret = $accepted->json('accessToken');
        $refreshSecret = $accepted->json('refreshToken');
        $this->assertIsString($accessSecret);
        $this->assertIsString($refreshSecret);

        $user = AsabUser::where('email', 'invite-family@x.test')->firstOrFail();
        $this->assertSame('accepted', $invitation->fresh()->status);
        $this->assertSame(1, CompanyUser::where('company_id', $company->id)->where('user_id', $user->id)->count());

        $access = PersonalAccessToken::findToken($accessSecret);
        $refresh = PersonalAccessToken::findToken($refreshSecret);
        $this->assertNotNull($access);
        $this->assertNotNull($refresh);
        $this->assertNotNull($access->session_id);
        $this->assertSame($access->session_id, $refresh->session_id);
        $session = AdminSession::findOrFail($access->session_id);
        $this->assertSame($user->id, $session->user_id);
        $this->assertSame($access->id, $session->current_access_token_id);
        $this->assertSame($refresh->id, $session->current_refresh_token_id);

        $this->withToken($accessSecret)->getJson('/api/v1/auth/me')->assertOk();
        $rotated = $this->postJson('/api/v1/auth/refresh', ['refreshToken' => $refreshSecret])->assertOk();
        $nextAccessSecret = $rotated->json('accessToken');
        $nextRefreshSecret = $rotated->json('refreshToken');
        $this->assertSame($access->session_id, PersonalAccessToken::findToken($nextAccessSecret)->session_id);
        $this->assertSame($access->session_id, PersonalAccessToken::findToken($nextRefreshSecret)->session_id);
        Auth::forgetGuards();
        $this->withToken($accessSecret)->getJson('/api/v1/auth/me')->assertUnauthorized();
        Auth::forgetGuards();
        $this->withToken($nextAccessSecret)->getJson('/api/v1/auth/me')->assertOk();

        Auth::forgetGuards();
        $this->withToken($nextAccessSecret)->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->assertNotNull($session->fresh()->revoked_at);
        $this->assertSame(0, PersonalAccessToken::where('session_id', $session->id)->count());
        Auth::forgetGuards();
        $this->withToken($nextAccessSecret)->getJson('/api/v1/auth/me')->assertUnauthorized();

        $userCount = AsabUser::count();
        $membershipCount = CompanyUser::where('company_id', $company->id)->count();
        $this->postJson('/api/v1/company/invitations/accept', [
            'token' => $invitation->token,
            'name' => 'Invited Head',
            'password' => 'synthetic-password-2026',
        ])->assertStatus(422);

        $this->assertSame($userCount, AsabUser::count());
        $this->assertSame($membershipCount, CompanyUser::where('company_id', $company->id)->count());
        $this->assertSame('accepted', $invitation->fresh()->status);
        $this->assertSame(1, AdminSession::where('user_id', $user->id)->count());
    }

    public function test_expired_invitation_is_marked_expired_without_creating_identity_or_session(): void
    {
        $company = AsabCompany::create(['name' => 'Expired Invite Co', 'plan' => 'Professional', 'status' => 'active']);
        $invitation = CompanyInvitation::create([
            'company_id' => $company->id,
            'email' => 'expired-invite@x.test',
            'role_key' => 'head',
            'token' => Str::random(64),
            'status' => 'pending',
            'expires_at' => now()->subSecond(),
            'created_at' => now()->subDays(8),
        ]);

        $beforeUsers = AsabUser::count();
        $this->postJson('/api/v1/company/invitations/accept', [
            'token' => $invitation->token,
            'name' => 'Expired Invite',
            'password' => 'synthetic-password-2026',
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVITATION_EXPIRED');

        $this->assertSame('expired', $invitation->fresh()->status);
        $this->assertSame($beforeUsers, AsabUser::count());
        $this->assertSame(0, AdminSession::count());
    }
}
