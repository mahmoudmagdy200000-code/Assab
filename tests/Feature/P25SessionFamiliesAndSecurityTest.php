<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\PersonalAccessToken;
use Modules\Admin\Models\AdminSession;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Notifications\TwoFactorCodeNotification;
use Modules\Admin\Services\AuthService;
use Modules\Admin\Services\TwoFactorService;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class P25SessionFamiliesAndSecurityTest extends TestCase
{
    use RefreshDatabase;

    private AsabUser $user;
    private AsabUser $otherUser;
    private AuthService $auth;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('admin.session_families_enabled', true);
        $this->auth = app(AuthService::class);

        $this->user = AsabUser::create([
            'name' => 'Session Owner',
            'email' => 'owner@asab.test',
            'phone' => '+966501234567',
            'password' => 'SecurePass123!',
            'status' => 'active',
            'role' => 'admin',
        ]);
        AsabUserRole::create(['user_id' => $this->user->id, 'role_key' => 'admin']);

        $this->otherUser = AsabUser::create([
            'name' => 'Other User',
            'email' => 'other@asab.test',
            'password' => 'SecurePass123!',
            'status' => 'active',
            'role' => 'admin',
        ]);
        AsabUserRole::create(['user_id' => $this->otherUser->id, 'role_key' => 'admin']);
    }

    public function test_three_logins_return_three_logical_session_rows_and_selective_revoke(): void
    {
        $f1 = $this->auth->issueSessionFamily($this->user, false, 'Chrome Windows', '10.1.1.1');
        $f2 = $this->auth->issueSessionFamily($this->user, false, 'Safari macOS', '10.1.1.2');
        $f3 = $this->auth->issueSessionFamily($this->user, false, 'Mobile iOS', '10.1.1.3');

        // 3 logins create 6 PersonalAccessToken rows (3 access + 3 refresh).
        $this->assertSame(6, PersonalAccessToken::where('tokenable_id', $this->user->id)->count());

        // GET /auth/sessions must return 3 logical rows, not 6.
        $res = $this->withToken($f1['accessToken'])->getJson('/api/v1/auth/sessions');
        $res->assertStatus(200);
        $items = $res->json('data');
        $this->assertCount(3, $items);

        $ids = array_column($items, 'id');
        $this->assertContains($f1['sessionId'], $ids);
        $this->assertContains($f2['sessionId'], $ids);
        $this->assertContains($f3['sessionId'], $ids);

        $currentRows = array_values(array_filter($items, fn ($r) => ($r['current'] ?? false) === true));
        $this->assertCount(1, $currentRows);
        $this->assertSame($f1['sessionId'], $currentRows[0]['id']);

        // Refreshing f2 rotates tokens but keeps 3 logical rows with same sessionId.
        $this->app['auth']->forgetGuards();
        $refreshed2 = $this->postJson('/api/v1/auth/refresh', ['refreshToken' => $f2['refreshToken']]);
        $refreshed2->assertStatus(200);
        $f2NewAccess = $refreshed2->json('accessToken');
        $f2NewRefresh = $refreshed2->json('refreshToken');

        $this->app['auth']->forgetGuards();
        $afterRefresh = $this->withToken($f1['accessToken'])->getJson('/api/v1/auth/sessions');
        $afterRefresh->assertStatus(200);
        $this->assertCount(3, $afterRefresh->json('data'));

        // Cross-user isolation: otherUser cannot revoke user's f3 session.
        $otherSession = $this->auth->issueSessionFamily($this->otherUser, false, 'Other Device', '10.2.2.2');
        $this->app['auth']->forgetGuards();
        $this->withToken($otherSession['accessToken'])
            ->deleteJson('/api/v1/auth/sessions/'.$f3['sessionId'])
            ->assertStatus(204);
        $this->assertNull(AdminSession::find($f3['sessionId'])->revoked_at);

        // Selective revoke of f3 reduces list to 2 and denies only f3's access+refresh tokens.
        $this->app['auth']->forgetGuards();
        $this->withToken($f1['accessToken'])
            ->deleteJson('/api/v1/auth/sessions/'.$f3['sessionId'])
            ->assertStatus(204);

        $afterRevoke = $this->withToken($f1['accessToken'])->getJson('/api/v1/auth/sessions');
        $afterRevoke->assertStatus(200);
        $this->assertCount(2, $afterRevoke->json('data'));

        // Revoked f3 access & refresh denied.
        $this->app['auth']->forgetGuards();
        $this->withToken($f3['accessToken'])->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->postJson('/api/v1/auth/refresh', ['refreshToken' => $f3['refreshToken']])->assertStatus(401);

        // Unaffected f1 & f2 remain valid.
        $this->app['auth']->forgetGuards();
        $this->withToken($f2NewAccess)->getJson('/api/v1/auth/me')->assertStatus(200);
        $this->postJson('/api/v1/auth/refresh', ['refreshToken' => $f2NewRefresh])->assertStatus(200);

        // Expired session is omitted from GET /auth/sessions.
        AdminSession::where('id', $f2['sessionId'])->update(['expires_at' => now()->subMinute()]);
        $this->app['auth']->forgetGuards();
        $afterExpiry = $this->withToken($f1['accessToken'])->getJson('/api/v1/auth/sessions');
        $afterExpiry->assertStatus(200);
        $this->assertCount(1, $afterExpiry->json('data'));
        $this->assertSame($f1['sessionId'], $afterExpiry->json('data.0.id'));
    }

    public function test_two_factor_backup_codes_are_single_use_and_sms_masks_phone(): void
    {
        Notification::fake();

        $twoFactor = app(TwoFactorService::class);
        $setup = $twoFactor->setup($this->user, 'sms');
        $this->assertArrayHasKey('sentTo', $setup);
        $this->assertStringNotContainsString('501234567', $setup['sentTo']);
        Notification::assertSentTo($this->user, TwoFactorCodeNotification::class);

        $code = (new Google2FA())->getCurrentOtp($this->user->fresh()->two_factor_secret);
        $confirmed = $twoFactor->confirm($this->user->fresh(), $code);
        $backupCodes = $confirmed['backupCodes'];
        $this->assertCount(8, $backupCodes);

        // First use of backup code succeeds; second use of same code fails atomically.
        $firstBackup = $backupCodes[0];
        $this->assertTrue($twoFactor->verify($this->user->fresh(), $firstBackup));
        $this->assertFalse($twoFactor->verify($this->user->fresh(), $firstBackup));
        $this->assertCount(7, $this->user->fresh()->two_factor_backup_codes);
    }
}
