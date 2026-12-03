<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Admin\Models\AdminSession;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyInvitation;
use Modules\Admin\Models\CompanySubscription;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Mail\CompanyInvitationMail;
use Modules\Admin\Notifications\UserPasswordResetNotification;
use Modules\Admin\Models\Plan;
use Modules\Admin\Services\AuthService;
use Modules\Branch\Models\Branch;
use Tests\TestCase;

class CompanyAdminOriginalGapsTest extends TestCase
{
    use RefreshDatabase;

    private AsabUser $platformAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['admin.session_families_enabled' => true]);
        Mail::fake();

        $this->platformAdmin = AsabUser::create([
            'name' => 'Platform Admin', 'email' => 'platform-gap-admin@x.test',
            'password' => 'synthetic-password-2026', 'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $this->platformAdmin->id, 'role_key' => 'admin', 'scope' => 'all']);
    }

    public function test_company_admin_reset_revokes_every_old_access_and_refresh_family(): void
    {
        Notification::fake();
        $company = $this->companyWithSubscription('Reset Sessions Co');
        $company->update(['admin_email' => 'reset-family@x.test']);
        $admin = AsabUser::create([
            'company_id' => $company->id, 'name' => 'Company Admin', 'email' => 'reset-family@x.test',
            'password' => 'synthetic-password-2026', 'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $admin->id, 'role_key' => 'company-admin', 'scope' => 'all']);
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $admin->id, 'role_key' => 'company-admin', 'status' => 'active']);
        $auth = app(AuthService::class);
        $families = [
            $auth->issueSessionFamily($admin, false, 'desktop', '127.0.0.1', 'gap-test-desktop'),
            $auth->issueSessionFamily($admin, false, 'mobile', '127.0.0.1', 'gap-test-mobile'),
        ];

        $this->actingAs($this->platformAdmin, 'sanctum')
            ->postJson("/api/v1/admin/companies/{$company->id}/admin/reset-password")
            ->assertOk()
            ->assertJsonPath('emailSent', true);

        $sessions = AdminSession::where('user_id', $admin->id)->orderBy('id')->get();
        $this->assertCount(2, $sessions);
        foreach ($families as $family) {
            $this->assertNull(PersonalAccessToken::findToken($family['accessToken']));
            $this->assertNull(PersonalAccessToken::findToken($family['refreshToken']));
            Auth::forgetGuards();
            $this->withToken($family['accessToken'])->getJson('/api/v1/auth/me')->assertUnauthorized();
            $this->postJson('/api/v1/auth/refresh', ['refreshToken' => $family['refreshToken']])->assertUnauthorized();
        }
        $this->assertTrue($sessions->every(fn (AdminSession $session) => $session->revoked_at !== null));
        $this->assertTrue((bool) $admin->fresh()->must_change_password);

        $resetNotice = Notification::sent($admin, UserPasswordResetNotification::class)->first();
        $this->assertNotNull($resetNotice);
        $temporaryPassword = (new \ReflectionProperty(UserPasswordResetNotification::class, 'temporaryPassword'))
            ->getValue($resetNotice);

        $temporaryLogin = $this->postJson('/api/v1/auth/login', [
            'email' => $admin->email, 'password' => $temporaryPassword,
        ])->assertOk();
        $temporaryAccess = $temporaryLogin->json('accessToken');
        $this->withToken($temporaryAccess)->getJson('/api/v1/company/me/dashboard')
            ->assertForbidden()
            ->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');
        $this->withToken($temporaryAccess)->postJson('/api/v1/auth/change-password', [
            'currentPassword' => $temporaryPassword,
            'newPassword' => 'Reset-Admin-Chosen-Pass-48!',
        ])->assertNoContent();

        $freshLogin = $this->postJson('/api/v1/auth/login', [
            'email' => $admin->email, 'password' => 'Reset-Admin-Chosen-Pass-48!',
        ])->assertOk();
        $this->withToken($freshLogin->json('accessToken'))->getJson('/api/v1/company/me/dashboard')->assertOk();
    }

    public function test_member_role_change_reconciles_membership_grant_and_retains_other_scoped_grants(): void
    {
        $company = $this->companyWithSubscription();
        $memberBrand = $this->brand($company);
        $memberBranch = $this->branch($company, $memberBrand);
        $independentBranch = $this->branch($company, $memberBrand);
        $admin = $this->companyAdmin($company);
        $member = AsabUser::create([
            'company_id' => $company->id, 'name' => 'Member', 'email' => 'role-change@x.test',
            'password' => 'synthetic-password-2026', 'status' => 'active',
        ]);
        $membership = CompanyUser::create([
            'company_id' => $company->id, 'user_id' => $member->id, 'role_key' => 'accountant',
            'brand_id' => $memberBrand->id, 'status' => 'active',
        ]);
        $accountant = AsabUserRole::create([
            'user_id' => $member->id, 'role_key' => 'accountant', 'scope' => 'brand',
            'brand_ids' => [$memberBrand->id], 'restaurant_ids' => [], 'branch_ids' => [],
        ]);
        $branchGrant = AsabUserRole::create([
            'user_id' => $member->id, 'role_key' => 'branch', 'scope' => 'branch',
            'brand_ids' => [], 'restaurant_ids' => [], 'branch_ids' => [$independentBranch->id],
        ]);
        $memberFamily = app(AuthService::class)->issueSessionFamily($member, false, 'member-device', '127.0.0.1', 'role-change-test');

        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/company/me/users/{$membership->id}", [
            'roleKey' => 'branch', 'branchId' => $memberBranch->id,
        ])->assertOk();

        $this->assertSame('branch', $membership->fresh()->role_key);
        $this->assertSame($memberBranch->id, $membership->fresh()->branch_id);
        $this->assertNull($accountant->fresh());
        $this->assertDatabaseMissing('asab_user_roles', ['user_id' => $member->id, 'role_key' => 'accountant']);
        $this->assertEqualsCanonicalizing([$independentBranch->id, $memberBranch->id], $branchGrant->fresh()->branch_ids);
        $this->assertNotNull(AdminSession::whereKey($memberFamily['sessionId'])->value('revoked_at'));
        Auth::forgetGuards();
        $this->withToken($memberFamily['accessToken'])->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->postJson('/api/v1/auth/refresh', ['refreshToken' => $memberFamily['refreshToken']])->assertUnauthorized();
        $freshFamily = app(AuthService::class)->issueSessionFamily($member->fresh(), false, 'post-change', '127.0.0.1', 'role-change-authz-test');
        Auth::forgetGuards();
        $this->withToken($freshFamily['accessToken'])->getJson('/api/v1/branch/overview')->assertOk();
    }

    public function test_role_change_fails_closed_when_preserving_an_earlier_independent_role_would_keep_wrong_primary(): void
    {
        $company = $this->companyWithSubscription();
        $memberBrand = $this->brand($company);
        $independentBrand = $this->brand($company);
        $memberBranch = $this->branch($company, $memberBrand);
        $admin = $this->companyAdmin($company);
        $member = AsabUser::create([
            'company_id' => $company->id, 'name' => 'Conflict Member', 'email' => 'role-conflict@x.test',
            'password' => 'synthetic-password-2026', 'status' => 'active',
        ]);
        $membership = CompanyUser::create([
            'company_id' => $company->id, 'user_id' => $member->id, 'role_key' => 'accountant',
            'brand_id' => $memberBrand->id, 'status' => 'active',
        ]);
        $memberGrant = AsabUserRole::create([
            'user_id' => $member->id, 'role_key' => 'accountant', 'scope' => 'brand',
            'brand_ids' => [$memberBrand->id], 'restaurant_ids' => [], 'branch_ids' => [],
        ]);
        $independentGrant = AsabUserRole::create([
            'user_id' => $member->id, 'role_key' => 'accountant', 'scope' => 'brand',
            'brand_ids' => [$independentBrand->id], 'restaurant_ids' => [], 'branch_ids' => [],
        ]);

        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/company/me/users/{$membership->id}", [
            'roleKey' => 'branch', 'branchId' => $memberBranch->id,
        ])->assertStatus(409)->assertJsonPath('error.code', 'ROLE_ASSIGNMENT_CONFLICT');

        $this->assertSame('accountant', $membership->fresh()->role_key);
        $this->assertSame([$memberBrand->id], $memberGrant->fresh()->brand_ids);
        $this->assertSame([$independentBrand->id], $independentGrant->fresh()->brand_ids);
        $this->assertDatabaseMissing('asab_user_roles', ['user_id' => $member->id, 'role_key' => 'branch']);
    }

    public function test_role_change_fails_closed_when_duplicate_independent_grants_overlap_membership_resource(): void
    {
        $company = $this->companyWithSubscription();
        $memberBrand = $this->brand($company);
        $memberBranch = $this->branch($company, $memberBrand);
        $admin = $this->companyAdmin($company);
        $member = AsabUser::create([
            'company_id' => $company->id, 'name' => 'Duplicate Member', 'email' => 'duplicate-grant@x.test',
            'password' => 'synthetic-password-2026', 'status' => 'active',
        ]);
        $membership = CompanyUser::create([
            'company_id' => $company->id, 'user_id' => $member->id, 'role_key' => 'accountant',
            'brand_id' => $memberBrand->id, 'status' => 'active',
        ]);
        // The first row may be the independent grant; no provenance distinguishes it.
        $independentGrant = AsabUserRole::create([
            'user_id' => $member->id, 'role_key' => 'accountant', 'scope' => 'brand',
            'brand_ids' => [$memberBrand->id], 'restaurant_ids' => [], 'branch_ids' => [],
        ]);
        $membershipGrant = AsabUserRole::create([
            'user_id' => $member->id, 'role_key' => 'accountant', 'scope' => 'brand',
            'brand_ids' => [$memberBrand->id], 'restaurant_ids' => [], 'branch_ids' => [],
        ]);

        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/company/me/users/{$membership->id}", [
            'roleKey' => 'branch', 'branchId' => $memberBranch->id,
        ])->assertStatus(409)->assertJsonPath('error.code', 'ROLE_ASSIGNMENT_CONFLICT');

        $this->assertSame('accountant', $membership->fresh()->role_key);
        $this->assertSame([$memberBrand->id], $independentGrant->fresh()->brand_ids);
        $this->assertSame([$memberBrand->id], $membershipGrant->fresh()->brand_ids);
        $this->assertDatabaseMissing('asab_user_roles', ['user_id' => $member->id, 'role_key' => 'branch']);
    }

    public function test_same_role_scope_change_from_all_to_brand_fails_closed_without_side_effects(): void
    {
        $company = $this->companyWithSubscription();
        $brand = $this->brand($company);
        $admin = $this->companyAdmin($company);
        $member = AsabUser::create([
            'company_id' => $company->id, 'name' => 'Global Head', 'email' => 'all-to-brand@x.test',
            'password' => 'synthetic-password-2026', 'status' => 'active',
        ]);
        $membership = CompanyUser::create([
            'company_id' => $company->id, 'user_id' => $member->id, 'role_key' => 'head',
            'status' => 'active',
        ]);
        $globalGrant = AsabUserRole::create([
            'user_id' => $member->id, 'role_key' => 'head', 'scope' => 'all',
            'brand_ids' => [], 'restaurant_ids' => [], 'branch_ids' => [],
        ]);
        $family = app(AuthService::class)->issueSessionFamily($member, false, 'global-member', '127.0.0.1', 'scope-conflict-test');

        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/company/me/users/{$membership->id}", [
            'roleKey' => 'head', 'brandId' => $brand->id,
        ])->assertStatus(409)->assertJsonPath('error.code', 'ROLE_ASSIGNMENT_CONFLICT');

        $this->assertSame('head', $membership->fresh()->role_key);
        $this->assertNull($membership->fresh()->brand_id);
        $this->assertSame('all', $globalGrant->fresh()->scope);
        $this->assertSame([], $globalGrant->fresh()->brand_ids);
        $this->assertDatabaseMissing('asab_user_roles', [
            'user_id' => $member->id, 'role_key' => 'head', 'scope' => 'brand',
        ]);
        $this->assertNull(AdminSession::whereKey($family['sessionId'])->value('revoked_at'));
        $this->assertNotNull(PersonalAccessToken::findToken($family['accessToken']));
        $this->assertNotNull(PersonalAccessToken::findToken($family['refreshToken']));
    }

    public function test_same_role_scope_change_fails_when_an_earlier_primary_scope_conflicts(): void
    {
        $company = $this->companyWithSubscription();
        $brand = $this->brand($company);
        $independentBranch = $this->branch($company, $brand);
        $admin = $this->companyAdmin($company);
        $member = AsabUser::create([
            'company_id' => $company->id, 'name' => 'Scoped Head', 'email' => 'primary-scope-conflict@x.test',
            'password' => 'synthetic-password-2026', 'status' => 'active',
        ]);
        $membership = CompanyUser::create([
            'company_id' => $company->id, 'user_id' => $member->id, 'role_key' => 'head',
            'status' => 'active',
        ]);
        $primary = AsabUserRole::create([
            'user_id' => $member->id, 'role_key' => 'head', 'scope' => 'branch',
            'brand_ids' => [], 'restaurant_ids' => [], 'branch_ids' => [$independentBranch->id],
        ]);

        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/company/me/users/{$membership->id}", [
            'roleKey' => 'head', 'brandId' => $brand->id,
        ])->assertStatus(409)->assertJsonPath('error.code', 'ROLE_ASSIGNMENT_CONFLICT');

        $this->assertNull($membership->fresh()->brand_id);
        $this->assertSame('branch', $primary->fresh()->scope);
        $this->assertSame([$independentBranch->id], $primary->fresh()->branch_ids);
        $this->assertDatabaseMissing('asab_user_roles', [
            'user_id' => $member->id, 'role_key' => 'head', 'scope' => 'brand',
        ]);
    }

    public function test_same_role_brand_scope_change_updates_effective_resource_and_preserves_independent_ids(): void
    {
        $company = $this->companyWithSubscription();
        $oldBrand = $this->brand($company);
        $newBrand = $this->brand($company);
        $independentBrand = $this->brand($company);
        $admin = $this->companyAdmin($company);
        $member = AsabUser::create([
            'company_id' => $company->id, 'name' => 'Brand Head', 'email' => 'brand-scope-change@x.test',
            'password' => 'synthetic-password-2026', 'status' => 'active',
        ]);
        $membership = CompanyUser::create([
            'company_id' => $company->id, 'user_id' => $member->id, 'role_key' => 'head',
            'brand_id' => $oldBrand->id, 'status' => 'active',
        ]);
        $primary = AsabUserRole::create([
            'user_id' => $member->id, 'role_key' => 'head', 'scope' => 'brand',
            'brand_ids' => [$oldBrand->id, $independentBrand->id], 'restaurant_ids' => [], 'branch_ids' => [],
        ]);

        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/company/me/users/{$membership->id}", [
            'roleKey' => 'head', 'brandId' => $newBrand->id,
        ])->assertOk();

        $this->assertSame('head', $membership->fresh()->role_key);
        $this->assertSame($newBrand->id, $membership->fresh()->brand_id);
        $this->assertSame('brand', $primary->fresh()->scope);
        $this->assertEqualsCanonicalizing([$newBrand->id, $independentBrand->id], $primary->fresh()->brand_ids);
    }

    public function test_invite_rejects_branch_owned_by_another_company_without_side_effects(): void
    {
        $company = $this->companyWithSubscription();
        $otherCompany = $this->companyWithSubscription('Foreign Branch Co');
        $brand = $this->brand($company);
        $siblingBrand = $this->brand($company);
        $mismatchedBranch = $this->branch($company, $siblingBrand);
        $foreignBrand = $this->brand($otherCompany);
        $foreignBranch = $this->branch($otherCompany, $foreignBrand);
        $admin = $this->companyAdmin($company);
        $before = [AsabUser::count(), CompanyUser::count(), CompanyInvitation::count()];

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/company/me/users', [
            'email' => 'foreign-branch-invite@x.test', 'name' => 'Foreign Branch User',
            'roleKey' => 'branch', 'brandId' => $brand->id, 'branchId' => $foreignBranch->id,
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_ROLE_SCOPE');

        $this->assertSame($before, [AsabUser::count(), CompanyUser::count(), CompanyInvitation::count()]);
        Mail::assertNothingOutgoing();

        $this->postJson('/api/v1/company/me/users', [
            'email' => 'same-company-mismatch@x.test', 'name' => 'Mismatched Hierarchy User',
            'roleKey' => 'branch', 'brandId' => $brand->id, 'branchId' => $mismatchedBranch->id,
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_ROLE_SCOPE');
        $this->assertSame($before, [AsabUser::count(), CompanyUser::count(), CompanyInvitation::count()]);
        Mail::assertNothingOutgoing();
    }

    public function test_update_rejects_mismatched_brand_and_branch_without_mutation(): void
    {
        $company = $this->companyWithSubscription();
        $otherCompany = $this->companyWithSubscription('Foreign Update Co');
        $brand = $this->brand($company);
        $siblingBrand = $this->brand($company);
        $mismatchedBranch = $this->branch($company, $siblingBrand);
        $foreignBrand = $this->brand($otherCompany);
        $foreignBranch = $this->branch($otherCompany, $foreignBrand);
        $admin = $this->companyAdmin($company);
        $member = AsabUser::create(['company_id' => $company->id, 'name' => 'Member', 'email' => 'scope-update@x.test', 'password' => 'synthetic-password-2026', 'status' => 'active']);
        $membership = CompanyUser::create(['company_id' => $company->id, 'user_id' => $member->id, 'role_key' => 'branch', 'brand_id' => $brand->id, 'branch_id' => $this->branch($company, $brand)->id, 'status' => 'active']);
        $before = $membership->fresh()->toArray();

        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/company/me/users/{$membership->id}", [
            'brandId' => $brand->id, 'branchId' => $foreignBranch->id,
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_ROLE_SCOPE');

        $this->assertSame($before, $membership->fresh()->toArray());

        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/company/me/users/{$membership->id}", [
            'brandId' => $brand->id, 'branchId' => $mismatchedBranch->id,
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_ROLE_SCOPE');
        $this->assertSame($before, $membership->fresh()->toArray());
    }

    public function test_accept_revalidates_stale_invitation_hierarchy_before_creating_identity(): void
    {
        $company = $this->companyWithSubscription();
        $otherCompany = $this->companyWithSubscription('Foreign Acceptance Co');
        $brand = $this->brand($company);
        $foreignBrand = $this->brand($otherCompany);
        $foreignBranch = $this->branch($otherCompany, $foreignBrand);
        $invitation = CompanyInvitation::create([
            'company_id' => $company->id, 'email' => 'stale-hierarchy@x.test', 'role_key' => 'branch',
            'brand_id' => $brand->id, 'branch_id' => $foreignBranch->id, 'token' => Str::random(64),
            'status' => 'pending', 'expires_at' => now()->addDays(7), 'created_at' => now(),
        ]);

        $this->postJson('/api/v1/company/invitations/accept', [
            'token' => $invitation->token, 'name' => 'Stale Branch User', 'password' => 'synthetic-password-2026',
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_ROLE_SCOPE');

        $this->assertSame('pending', $invitation->fresh()->status);
        $this->assertDatabaseMissing('asab_users', ['email' => 'stale-hierarchy@x.test']);
        $this->assertDatabaseMissing('asab_company_users', ['company_id' => $company->id, 'user_id' => AsabUser::where('email', 'stale-hierarchy@x.test')->value('id')]);
        $this->assertSame(0, AdminSession::count());
    }

    public function test_accept_rejects_same_company_branch_under_a_different_invited_brand(): void
    {
        $company = $this->companyWithSubscription();
        $brand = $this->brand($company);
        $siblingBrand = $this->brand($company);
        $branch = $this->branch($company, $siblingBrand);
        $invitation = CompanyInvitation::create([
            'company_id' => $company->id, 'email' => 'same-company-stale@x.test', 'role_key' => 'branch',
            'brand_id' => $brand->id, 'branch_id' => $branch->id, 'token' => Str::random(64),
            'status' => 'pending', 'expires_at' => now()->addDays(7), 'created_at' => now(),
        ]);

        $this->postJson('/api/v1/company/invitations/accept', [
            'token' => $invitation->token, 'name' => 'Mismatched Hierarchy User', 'password' => 'synthetic-password-2026',
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_ROLE_SCOPE');

        $this->assertSame('pending', $invitation->fresh()->status);
        $this->assertDatabaseMissing('asab_users', ['email' => 'same-company-stale@x.test']);
        $this->assertSame(0, AdminSession::count());
    }

    public function test_invitation_resend_rotates_the_token_and_keeps_only_the_new_link_valid(): void
    {
        $company = $this->companyWithSubscription();
        $admin = $this->companyAdmin($company);
        $invitation = CompanyInvitation::create([
            'company_id' => $company->id, 'email' => 'resend-invite@x.test', 'role_key' => 'head',
            'token' => Str::random(64), 'status' => 'pending', 'expires_at' => now()->addDay(), 'created_at' => now(),
        ]);
        $oldToken = $invitation->token;

        $this->actingAs($admin, 'sanctum')->postJson("/api/v1/company/invitations/{$invitation->id}/resend")
            ->assertStatus(202);

        $invitation->refresh();
        $this->assertNotSame($oldToken, $invitation->token);
        $this->assertTrue($invitation->expires_at->greaterThan(now()->addDays(6)));
        $this->assertSame('pending', $invitation->status);
        $this->assertSame(1, CompanyInvitation::where('company_id', $company->id)->where('email', $invitation->email)->count());
        Mail::assertQueued(CompanyInvitationMail::class, fn (CompanyInvitationMail $mail): bool => str_contains($mail->acceptUrl, $invitation->token));

        $this->postJson('/api/v1/company/invitations/accept', [
            'token' => $oldToken, 'name' => 'Old Invitation Link', 'password' => 'synthetic-password-2026',
        ])->assertStatus(422);
        $this->postJson('/api/v1/company/invitations/accept', [
            'token' => $invitation->token, 'name' => 'Resent Invitation Link', 'password' => 'synthetic-password-2026',
        ])->assertOk();
        $this->assertSame('accepted', $invitation->fresh()->status);
        $this->assertSame(1, AsabUser::where('email', $invitation->email)->count());
    }

    public function test_invalid_or_empty_membership_scope_is_rejected_without_side_effects(): void
    {
        $company = $this->companyWithSubscription();
        $brandA = $this->brand($company);
        $brandB = $this->brand($company);
        $branchB = $this->branch($company, $brandB);
        $admin = $this->companyAdmin($company);
        $before = [AsabUser::count(), CompanyUser::count(), CompanyInvitation::count()];

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/company/me/users', [
            'email' => 'empty-accountant-scope@x.test', 'name' => 'Empty Scope', 'roleKey' => 'accountant',
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_ROLE_SCOPE');

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/company/me/users', [
            'email' => 'wrong-parent-scope@x.test', 'name' => 'Wrong Parent', 'roleKey' => 'branch',
            'brandId' => $brandA->id, 'branchId' => $branchB->id,
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_ROLE_SCOPE');

        $this->assertSame($before, [AsabUser::count(), CompanyUser::count(), CompanyInvitation::count()]);
        Mail::assertNothingOutgoing();
    }

    public function test_login_is_denied_for_company_identity_without_active_membership_or_session_side_effects(): void
    {
        $company = $this->companyWithSubscription();
        $user = AsabUser::create([
            'company_id' => $company->id, 'name' => 'Unapproved Identity', 'email' => 'unapproved-login@x.test',
            'password' => 'synthetic-password-2026', 'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $user->id, 'role_key' => 'head', 'scope' => 'all']);

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email, 'password' => 'synthetic-password-2026',
        ])->assertStatus(403)->assertJsonPath('error.code', 'MEMBERSHIP_INACTIVE');

        $this->assertSame(0, AdminSession::where('user_id', $user->id)->count());
        $this->assertSame(0, PersonalAccessToken::where('tokenable_id', $user->id)->count());
        $this->assertNull($user->fresh()->last_login_at);
    }

    public function test_inactive_brand_and_branch_scopes_are_rejected_across_invite_update_and_accept(): void
    {
        $company = $this->companyWithSubscription();
        $activeBrand = $this->brand($company);
        $inactiveBrand = $this->brand($company);
        $inactiveBrand->update(['status' => 'inactive']);
        $activeBranch = $this->branch($company, $activeBrand);
        $inactiveBranch = $this->branch($company, $activeBrand);
        $inactiveBranch->update(['is_active' => false]);
        $admin = $this->companyAdmin($company);
        $before = [AsabUser::count(), CompanyUser::count(), CompanyInvitation::count()];

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/company/me/users', [
            'email' => 'inactive-brand-invite@x.test', 'name' => 'Inactive Brand',
            'roleKey' => 'accountant', 'brandId' => $inactiveBrand->id,
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_ROLE_SCOPE');
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/company/me/users', [
            'email' => 'inactive-branch-invite@x.test', 'name' => 'Inactive Branch',
            'roleKey' => 'branch', 'brandId' => $activeBrand->id, 'branchId' => $inactiveBranch->id,
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_ROLE_SCOPE');
        $this->assertSame($before, [AsabUser::count(), CompanyUser::count(), CompanyInvitation::count()]);
        Mail::assertNothingOutgoing();

        $member = AsabUser::create([
            'company_id' => $company->id, 'name' => 'Scope Member', 'email' => 'scope-member@x.test',
            'password' => 'synthetic-password-2026', 'status' => 'active',
        ]);
        $membership = CompanyUser::create([
            'company_id' => $company->id, 'user_id' => $member->id, 'role_key' => 'branch',
            'branch_id' => $activeBranch->id, 'status' => 'active',
        ]);
        AsabUserRole::create([
            'user_id' => $member->id, 'role_key' => 'branch', 'scope' => 'branch',
            'branch_ids' => [$activeBranch->id], 'brand_ids' => [], 'restaurant_ids' => [],
        ]);
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/company/me/users/{$membership->id}", [
            'roleKey' => 'branch', 'brandId' => $activeBrand->id, 'branchId' => $inactiveBranch->id,
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_ROLE_SCOPE');
        $this->assertSame($activeBranch->id, $membership->fresh()->branch_id);
        $this->assertSame([$activeBranch->id], AsabUserRole::where('user_id', $member->id)->firstOrFail()->branch_ids);

        $invitation = CompanyInvitation::create([
            'company_id' => $company->id, 'email' => 'stale-inactive-branch@x.test', 'role_key' => 'branch',
            'brand_id' => $activeBrand->id, 'branch_id' => $activeBranch->id, 'token' => Str::random(64),
            'status' => 'pending', 'expires_at' => now()->addDays(7), 'created_at' => now(),
        ]);
        $activeBranch->update(['is_active' => false]);
        $this->postJson('/api/v1/company/invitations/accept', [
            'token' => $invitation->token, 'name' => 'Stale Scope User', 'password' => 'synthetic-password-2026',
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_ROLE_SCOPE');
        $this->assertSame('pending', $invitation->fresh()->status);
        $this->assertDatabaseMissing('asab_users', ['email' => $invitation->email]);
    }

    private function companyWithSubscription(string $name = 'Original Gaps Co'): AsabCompany
    {
        $company = AsabCompany::create(['name' => $name, 'plan' => 'Professional', 'status' => 'active']);
        $plan = Plan::create([
            'code' => 'gap-'.Str::lower(Str::random(10)), 'name_ar' => 'Gap Plan', 'name_en' => 'Gap Plan',
            'price_monthly' => 0, 'price_annual' => 0, 'max_brands' => 10, 'max_restaurants' => 10,
            'max_branches' => 20, 'max_users' => 50, 'storage_gb' => null, 'modules_included' => [], 'status' => 'active', 'sort_order' => 1,
        ]);
        CompanySubscription::create([
            'company_id' => $company->id, 'plan_id' => $plan->id, 'status' => 'active', 'billing_cycle' => 'monthly',
            'current_period_start' => now(), 'current_period_end' => now()->addMonth(), 'start_date' => now(), 'auto_renew' => false,
        ]);

        return $company;
    }

    private function companyAdmin(AsabCompany $company): AsabUser
    {
        $admin = AsabUser::create(['company_id' => $company->id, 'name' => 'Company Admin', 'email' => 'owner-'.$company->id.'@x.test', 'password' => 'synthetic-password-2026', 'status' => 'active']);
        AsabUserRole::create(['user_id' => $admin->id, 'role_key' => 'company-admin', 'scope' => 'all']);
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $admin->id, 'role_key' => 'company-admin', 'status' => 'active']);

        return $admin;
    }

    private function brand(AsabCompany $company): AsabBrand
    {
        return AsabBrand::create(['company_id' => $company->id, 'name' => 'Brand '.Str::random(5), 'sub_status' => 'active', 'status' => 'active']);
    }

    private function branch(AsabCompany $company, AsabBrand $brand): Branch
    {
        return Branch::factory()->create(['asab_company_id' => $company->id, 'asab_brand_id' => $brand->id]);
    }
}
