<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Modules\Admin\Models\ApiKey;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Webhook;
use Modules\Admin\Services\ApiKeyService;
use Modules\Admin\Services\OutboundWebhookUrlValidator;
use Modules\Admin\Services\WebhookService;
use Tests\TestCase;

class P09ApiKeyAndWebhookSecurityTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $companyA;
    private AsabCompany $companyB;
    private AsabUser $adminA;
    private AsabUser $adminB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->companyA = AsabCompany::create([
            'name' => 'Company A',
            'contact_name' => 'Admin A',
            'contact_email' => 'admin-a@example.test',
            'status' => 'active',
            'plan' => 'enterprise',
        ]);

        $this->companyB = AsabCompany::create([
            'name' => 'Company B',
            'contact_name' => 'Admin B',
            'contact_email' => 'admin-b@example.test',
            'status' => 'active',
            'plan' => 'enterprise',
        ]);

        $this->adminA = AsabUser::create([
            'name' => 'Admin A',
            'email' => 'admin-a@example.test',
            'password' => 'SecurePass123!',
            'status' => 'active',
            'role' => 'company-admin',
            'company_id' => $this->companyA->id,
        ]);

        $this->adminB = AsabUser::create([
            'name' => 'Admin B',
            'email' => 'admin-b@example.test',
            'password' => 'SecurePass123!',
            'status' => 'active',
            'role' => 'company-admin',
            'company_id' => $this->companyB->id,
        ]);

        CompanyUser::create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->adminA->id,
            'role_key' => 'company-admin',
            'status' => 'active',
        ]);

        AsabUserRole::create([
            'user_id' => $this->adminA->id,
            'role_key' => 'company-admin',
        ]);

        CompanyUser::create([
            'company_id' => $this->companyB->id,
            'user_id' => $this->adminB->id,
            'role_key' => 'company-admin',
            'status' => 'active',
        ]);

        AsabUserRole::create([
            'user_id' => $this->adminB->id,
            'role_key' => 'company-admin',
        ]);

        // Synthetic test route using existing asab.apikey middleware (no real production route added).
        Route::middleware('asab.apikey:operations:read')
            ->get('/api/v1/_test/p09/apikey-probe', function (Request $request) {
                return response()->json([
                    'ok' => true,
                    'companyId' => $request->attributes->get('api_company_id'),
                ]);
            });
    }

    public function test_api_key_lifecycle_and_enforcement_boundaries(): void
    {
        $tokenA = $this->adminA->createToken('test-a')->plainTextToken;

        // 1. Create API key — plaintext returned once; DB stores only SHA-256 hash.
        $createRes = $this->withToken($tokenA)
            ->postJson('/api/v1/company/me/api-keys', [
                'name' => 'ERP Sync',
                'scopes' => ['operations:read', 'reports:read'],
                'expiresInDays' => 30,
            ]);

        $createRes->assertStatus(201);
        $plainKey = $createRes->json('key');
        $keyId = $createRes->json('id');
        $this->assertNotEmpty($plainKey);
        $this->assertStringStartsWith('asab_live_', $plainKey);

        $stored = ApiKey::findOrFail($keyId);
        $this->assertSame(hash('sha256', $plainKey), $stored->key_hash);
        $this->assertNotSame($plainKey, $stored->key_hash);

        // Listing never exposes plaintext key or key_hash.
        $listRes = $this->withToken($tokenA)->getJson('/api/v1/company/me/api-keys');
        $listRes->assertStatus(200);
        $listJson = json_encode($listRes->json());
        $this->assertStringNotContainsString($plainKey, $listJson);
        $this->assertStringNotContainsString($stored->key_hash, $listJson);

        // 2. Valid active key with required scope succeeds and updates last_used_at.
        $this->assertNull($stored->last_used_at);
        $probeOk = $this->withToken($plainKey)->getJson('/api/v1/_test/p09/apikey-probe');
        $probeOk->assertStatus(200)
            ->assertJsonPath('ok', true)
            ->assertJsonPath('companyId', $this->companyA->id);
        $this->assertNotNull($stored->fresh()->last_used_at);

        // 3. Missing / malformed key denied.
        $this->withHeaders(['Authorization' => ''])->getJson('/api/v1/_test/p09/apikey-probe')->assertStatus(401);
        $this->withToken('invalid_prefix_token')->getJson('/api/v1/_test/p09/apikey-probe')->assertStatus(401);

        // 4. Out-of-scope key denied with 403.
        $outOfScope = app(ApiKeyService::class)->create(
            $this->companyA->id,
            'Reports Only',
            ['reports:read'],
            10,
            $this->adminA->id,
        );
        $this->withToken($outOfScope['plainKey'])
            ->getJson('/api/v1/_test/p09/apikey-probe')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'INSUFFICIENT_SCOPE');

        // 5. Suspended company key denied and does not bump last_used_at.
        $this->companyA->update(['status' => 'suspended']);
        $lastUsedBefore = $stored->fresh()->last_used_at;
        $this->withToken($plainKey)
            ->getJson('/api/v1/_test/p09/apikey-probe')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'INVALID_API_KEY');
        $this->assertEquals($lastUsedBefore, $stored->fresh()->last_used_at);

        // Reactivate company A for remaining checks.
        $this->companyA->update(['status' => 'active']);
        $this->withToken($plainKey)->getJson('/api/v1/_test/p09/apikey-probe')->assertStatus(200);

        // 6. Expired key denied.
        $stored->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->withToken($plainKey)->getJson('/api/v1/_test/p09/apikey-probe')->assertStatus(401);
        $stored->forceFill(['expires_at' => now()->addDays(10)])->save();

        // 7. Cross-tenant isolation: Company B admin cannot revoke Company A's key.
        $this->app['auth']->forgetGuards();
        $tokenB = $this->adminB->createToken('test-b')->plainTextToken;
        $this->withToken($tokenB)
            ->deleteJson("/api/v1/company/me/api-keys/{$keyId}")
            ->assertStatus(404);
        $this->assertNull($stored->fresh()->revoked_at);

        // 8. Revoked key by Company A admin denied.
        $this->app['auth']->forgetGuards();
        $this->withToken($tokenA)
            ->deleteJson("/api/v1/company/me/api-keys/{$keyId}")
            ->assertStatus(204);
        $this->assertNotNull($stored->fresh()->revoked_at);
        $this->withToken($plainKey)->getJson('/api/v1/_test/p09/apikey-probe')->assertStatus(401);
    }

    public function test_deleted_company_api_key_is_denied(): void
    {
        $created = app(ApiKeyService::class)->create(
            $this->companyA->id,
            'Deleted Tenant Key',
            ['operations:read'],
            10,
            $this->adminA->id,
        );

        $this->companyA->delete();

        $this->withToken($created['plainKey'])
            ->getJson('/api/v1/_test/p09/apikey-probe')
            ->assertStatus(401);
    }

    public function test_webhook_registration_blocks_unsafe_destinations(): void
    {
        $tokenA = $this->adminA->createToken('test-a')->plainTextToken;

        $unsafeUrls = [
            'http://hooks.example.com/webhook',
            'https://user:pass@hooks.example.com/webhook',
            'https://localhost/webhook',
            'https://sub.localhost/webhook',
            'https://internal.local/webhook',
            'https://metadata.google.internal/computeMetadata/v1/',
            'https://127.0.0.1/webhook',
            'https://169.254.169.254/latest/meta-data/',
            'https://10.0.0.5/webhook',
            'https://172.16.0.10/webhook',
            'https://192.168.1.50/webhook',
            'https://100.64.0.1/webhook',
            'https://[::1]/webhook',
        ];

        foreach ($unsafeUrls as $url) {
            $res = $this->withToken($tokenA)->postJson('/api/v1/company/me/webhooks', [
                'url' => $url,
                'events' => ['operation.created'],
            ]);
            $res->assertStatus(422, "Expected 422 for unsafe URL: {$url}");
        }

        // Valid HTTPS public URL succeeds and returns whsec_ once.
        $ok = $this->withToken($tokenA)->postJson('/api/v1/company/me/webhooks', [
            'url' => 'https://hooks.example.com/events',
            'events' => ['operation.created'],
        ]);
        $ok->assertStatus(201);
        $this->assertStringStartsWith('whsec_', (string) $ok->json('secret'));

        $webhookId = $ok->json('id');
        // PATCH with unsafe URL is also rejected.
        $this->withToken($tokenA)
            ->patchJson("/api/v1/company/me/webhooks/{$webhookId}", ['url' => 'https://169.254.169.254/hook'])
            ->assertStatus(422);
    }

    public function test_webhook_delivery_blocks_dns_rebinding_redirects_and_suspended_company_and_redacts_secrets(): void
    {
        $validator = new OutboundWebhookUrlValidator();
        $resolvedIps = ['93.184.216.34'];
        $validator->setDnsResolver(function () use (&$resolvedIps) {
            return $resolvedIps;
        });

        $service = new WebhookService($validator);
        $created = $service->create(
            $this->companyA->id,
            'https://hooks.example.com/events',
            ['operation.created'],
            'Test hook',
            $this->adminA->id,
        );
        /** @var Webhook $webhook */
        $webhook = $created['model'];

        // 1. Valid public IP delivery succeeds, signs HMAC, pins CURLOPT_RESOLVE, and redacts sensitive tokens in response.
        $nextResponse = Http::response(
            '{"ok":true,"token":"super_secret_val","auth":"Bearer abcdef123456","leak":"whsec_secret999"}',
            200
        );
        $sentCount = 0;
        $capturedOptions = [];
        Http::fake(function ($request, array $options = []) use (&$nextResponse, &$sentCount, &$capturedOptions) {
            $sentCount++;
            $capturedOptions = $options;

            return $nextResponse;
        });

        $delivery = $service->deliver($webhook, 'operation.created', ['id' => 'op-1']);
        $this->assertSame(200, $delivery->status_code);
        $this->assertNull($delivery->error);
        $this->assertTrue($capturedOptions['verify'] ?? false);
        $this->assertFalse($capturedOptions['allow_redirects'] ?? true);
        $this->assertSame(
            ['hooks.example.com:443:93.184.216.34'],
            $capturedOptions['curl'][CURLOPT_RESOLVE] ?? null
        );
        $this->assertStringNotContainsString('super_secret_val', (string) $delivery->response);
        $this->assertStringNotContainsString('abcdef123456', (string) $delivery->response);
        $this->assertStringNotContainsString('whsec_secret999', (string) $delivery->response);
        $this->assertStringContainsString('[REDACTED]', (string) $delivery->response);

        Http::assertSent(function ($request) use ($created) {
            $sig = $request->header('X-ASAB-Signature')[0] ?? '';
            $expected = 'sha256='.hash_hmac('sha256', $request->body(), $created['secret']);

            return $request->url() === 'https://hooks.example.com/events'
                && hash_equals($expected, $sig)
                && ($request->header('X-ASAB-Event')[0] ?? '') === 'operation.created';
        });

        // 2. DNS rebinding to private/metadata IP blocks delivery before HTTP call.
        $sentBefore = $sentCount;
        $resolvedIps = ['169.254.169.254'];
        $rebindingDelivery = $service->deliver($webhook->fresh(), 'operation.created', ['id' => 'op-2']);
        $this->assertNull($rebindingDelivery->status_code);
        $this->assertNotNull($rebindingDelivery->error);
        $this->assertSame($sentBefore, $sentCount);

        // 3. Unresolvable DNS blocks delivery before HTTP call.
        $resolvedIps = [];
        $unresolvedDelivery = $service->deliver($webhook->fresh(), 'operation.created', ['id' => 'op-3']);
        $this->assertNull($unresolvedDelivery->status_code);
        $this->assertNotNull($unresolvedDelivery->error);
        $this->assertSame($sentBefore, $sentCount);

        // 4. Redirect response (302) is NOT followed and marked failed.
        $resolvedIps = ['93.184.216.34'];
        $nextResponse = Http::response('', 302, [
            'Location' => 'http://169.254.169.254/latest/meta-data/',
        ]);
        $redirectDelivery = $service->deliver($webhook->fresh(), 'operation.created', ['id' => 'op-4']);
        $this->assertSame(302, $redirectDelivery->status_code);
        $this->assertSame('Outbound webhook redirects are not allowed.', $redirectDelivery->error);
        $this->assertSame($sentBefore + 1, $sentCount);

        // 5. Suspended company prevents dispatchEvent and deliver.
        $sentBeforeSuspend = $sentCount;
        $this->companyA->update(['status' => 'suspended']);
        $service->dispatchEvent($this->companyA->id, 'operation.created', ['id' => 'op-5']);
        $this->assertSame($sentBeforeSuspend, $sentCount);

        // 6. Cross-tenant isolation on webhook endpoints.
        $this->companyA->update(['status' => 'active']);
        $tokenB = $this->adminB->createToken('test-b')->plainTextToken;
        $this->withToken($tokenB)->getJson("/api/v1/company/me/webhooks/{$webhook->id}/deliveries")->assertStatus(404);
        $this->withToken($tokenB)->deleteJson("/api/v1/company/me/webhooks/{$webhook->id}")->assertStatus(404);
    }

    public function test_webhook_delivery_pins_ipv6_and_custom_port_and_blocks_mixed_private_dns(): void
    {
        $validator = new OutboundWebhookUrlValidator();
        $resolvedIps = ['2606:2800:220:1:248:1893:25c8:1946'];
        $validator->setDnsResolver(function () use (&$resolvedIps) {
            return $resolvedIps;
        });

        $service = new WebhookService($validator);
        $created = $service->create(
            $this->companyA->id,
            'https://hooks.example.com:8443/events',
            ['operation.created'],
            'IPv6 & custom port hook',
            $this->adminA->id,
        );
        /** @var Webhook $webhook */
        $webhook = $created['model'];

        $sentCount = 0;
        $capturedOptions = [];
        Http::fake(function ($request, array $options = []) use (&$sentCount, &$capturedOptions) {
            $sentCount++;
            $capturedOptions = $options;

            return Http::response('{"ok":true}', 200);
        });

        // 1. IPv6 resolved IP is bracketed in CURLOPT_RESOLVE with parsed port 8443.
        $delivery = $service->deliver($webhook, 'operation.created', ['id' => 'op-v6']);
        $this->assertSame(200, $delivery->status_code);
        $this->assertNull($delivery->error);
        $this->assertTrue($capturedOptions['verify'] ?? false);
        $this->assertFalse($capturedOptions['allow_redirects'] ?? true);
        $this->assertSame(
            ['hooks.example.com:8443:[2606:2800:220:1:248:1893:25c8:1946]'],
            $capturedOptions['curl'][CURLOPT_RESOLVE] ?? null
        );
        $this->assertSame(1, $sentCount);

        // 2. Mixed public + private DNS resolution blocks delivery before HTTP call.
        $resolvedIps = ['93.184.216.34', '10.0.0.5'];
        $blockedDelivery = $service->deliver($webhook->fresh(), 'operation.created', ['id' => 'op-mixed']);
        $this->assertNull($blockedDelivery->status_code);
        $this->assertSame('Webhook destination resolves to a prohibited network address.', $blockedDelivery->error);
        $this->assertSame(1, $sentCount);
    }

    public function test_webhook_delivery_fails_closed_when_ip_pinning_is_unavailable(): void
    {
        $validator = new OutboundWebhookUrlValidator();
        $validator->setDnsResolver(fn () => ['93.184.216.34']);

        $service = new class($validator) extends WebhookService
        {
            protected function supportsPinnedResolution(): bool
            {
                return false;
            }
        };

        $created = $service->create(
            $this->companyA->id,
            'https://hooks.example.com/events',
            ['operation.created'],
            'Fail-closed pinning test',
            $this->adminA->id,
        );
        /** @var Webhook $webhook */
        $webhook = $created['model'];

        $sentCount = 0;
        Http::fake(function () use (&$sentCount) {
            $sentCount++;

            return Http::response('{"ok":true}', 200);
        });

        $delivery = $service->deliver($webhook, 'operation.created', ['id' => 'op-pin-unavailable']);

        $this->assertSame(0, $sentCount);
        Http::assertNothingSent();
        $this->assertNull($delivery->status_code);
        $this->assertNull($delivery->response);
        $this->assertSame('Webhook destination IP pinning is unavailable.', $delivery->error);
        $this->assertSame(1, $webhook->fresh()->failure_count);
    }
}
