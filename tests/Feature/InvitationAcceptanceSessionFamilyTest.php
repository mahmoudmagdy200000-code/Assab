<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Admin\Models\AdminSession;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\CompanyInvitation;
use Modules\Admin\Models\CompanySubscription;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Plan;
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
        $plan = Plan::create([
            'code' => 'invite-family-'.Str::lower(Str::random(10)), 'name_ar' => 'Invite family', 'name_en' => 'Invite family',
            'price_monthly' => 0, 'price_annual' => 0, 'max_brands' => null, 'max_restaurants' => null,
            'max_branches' => null, 'max_users' => 10, 'storage_gb' => null, 'modules_included' => [], 'status' => 'active', 'sort_order' => 1,
        ]);
        CompanySubscription::create([
            'company_id' => $company->id, 'plan_id' => $plan->id, 'status' => 'active', 'billing_cycle' => 'monthly',
            'current_period_start' => now(), 'current_period_end' => now()->addMonth(), 'start_date' => now(), 'auto_renew' => false,
        ]);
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

    public function test_acceptance_fails_closed_when_authoritative_subscription_is_missing(): void
    {
        $company = AsabCompany::create(['name' => 'No Subscription Invite Co', 'plan' => 'Professional', 'status' => 'active']);
        $invitation = CompanyInvitation::create([
            'company_id' => $company->id,
            'email' => 'no-subscription-invite@x.test',
            'role_key' => 'head',
            'token' => Str::random(64),
            'status' => 'pending',
            'expires_at' => now()->addDays(7),
            'created_at' => now(),
        ]);

        $this->postJson('/api/v1/company/invitations/accept', [
            'token' => $invitation->token,
            'name' => 'Invited Head',
            'password' => 'synthetic-password-2026',
        ])->assertStatus(404)->assertJsonPath('error.code', 'NO_SUBSCRIPTION');

        $this->assertSame('pending', $invitation->fresh()->status);
        $this->assertSame(0, AsabUser::count());
        $this->assertSame(0, CompanyUser::where('company_id', $company->id)->count());
        $this->assertSame(0, AdminSession::count());
    }

    public function test_accepting_for_existing_same_company_identity_preserves_its_password(): void
    {
        $company = AsabCompany::create(['name' => 'Existing Identity Co', 'plan' => 'Professional', 'status' => 'active']);
        $plan = Plan::create([
            'code' => 'existing-identity-'.Str::lower(Str::random(8)), 'name_ar' => 'Existing identity', 'name_en' => 'Existing identity',
            'price_monthly' => 0, 'price_annual' => 0, 'max_brands' => null, 'max_restaurants' => null,
            'max_branches' => null, 'max_users' => 10, 'storage_gb' => null, 'modules_included' => [], 'status' => 'active', 'sort_order' => 1,
        ]);
        CompanySubscription::create([
            'company_id' => $company->id, 'plan_id' => $plan->id, 'status' => 'active', 'billing_cycle' => 'monthly',
            'current_period_start' => now(), 'current_period_end' => now()->addMonth(), 'start_date' => now(), 'auto_renew' => false,
        ]);
        $user = AsabUser::create([
            'company_id' => $company->id, 'name' => 'Existing User', 'email' => 'existing-same-company@x.test',
            'password' => 'existing-password-2026', 'status' => 'active',
        ]);
        $existingHash = $user->password;
        $invitation = CompanyInvitation::create([
            'company_id' => $company->id, 'email' => $user->email, 'role_key' => 'head',
            'token' => Str::random(64), 'status' => 'pending', 'expires_at' => now()->addDays(7), 'created_at' => now(),
        ]);

        $this->postJson('/api/v1/company/invitations/accept', [
            'token' => $invitation->token, 'name' => 'Invitation Name', 'password' => 'invited-password-2026',
        ])->assertOk()->assertJsonPath('user.id', $user->id);

        $this->assertSame($user->id, AsabUser::where('email', $user->email)->sole()->id);
        $this->assertSame($existingHash, $user->fresh()->password);
        $this->assertTrue(Hash::check('existing-password-2026', $user->fresh()->password));
        $this->assertFalse(Hash::check('invited-password-2026', $user->fresh()->password));
        $this->assertSame('accepted', $invitation->fresh()->status);
        $this->assertSame(1, CompanyUser::where('company_id', $company->id)->where('user_id', $user->id)->count());
        $this->assertSame(1, AdminSession::where('user_id', $user->id)->count());
    }
}
