<?php

namespace Modules\Admin\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\Webhook;
use Modules\Admin\Models\WebhookDelivery;

/**
 * Tenant outbound webhooks (FE completion request §3.5). Deliveries are HMAC-SHA256
 * signed with the per-webhook secret (shown once at creation, encrypted at rest).
 */
class WebhookService
{
    private readonly OutboundWebhookUrlValidator $urlValidator;

    public function __construct(?OutboundWebhookUrlValidator $urlValidator = null)
    {
        $this->urlValidator = $urlValidator ?? new OutboundWebhookUrlValidator();
    }

    public function urlValidator(): OutboundWebhookUrlValidator
    {
        return $this->urlValidator;
    }
    /**
     * @return array{model: Webhook, secret: string}
     */
    public function create(string $companyId, string $url, array $events, ?string $description, ?string $createdById): array
    {
        $secret = 'whsec_'.Str::random(40);

        $model = Webhook::create([
            'company_id' => $companyId,
            'url' => $url,
            'events' => array_values($events),
            'secret' => $secret,
            'secret_prefix' => substr($secret, 0, 12),
            'is_active' => true,
            'description' => $description,
            'created_by_id' => $createdById,
        ]);

        return ['model' => $model, 'secret' => $secret];
    }

    /** Fan a single event out to all matching active webhooks for a company. */
    public function dispatchEvent(string $companyId, string $event, array $payload): void
    {
        $company = AsabCompany::where('id', $companyId)->first();
        if (! $company || in_array($company->status, ['suspended', 'inactive', 'cancelled', 'expired'], true)) {
            return;
        }

        Webhook::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->get()
            ->filter(fn (Webhook $w) => in_array($event, $w->events ?? [], true))
            ->each(fn (Webhook $w) => $this->deliver($w, $event, $payload));
    }

    /** Deliver one event to one webhook, recording the attempt. */
    public function deliver(Webhook $webhook, string $event, array $payload): WebhookDelivery
    {
        $company = AsabCompany::where('id', $webhook->company_id)->first();
        if (! $webhook->is_active || ! $company || in_array($company->status, ['suspended', 'inactive', 'cancelled', 'expired'], true)) {
            return WebhookDelivery::create([
                'webhook_id' => $webhook->id,
                'event' => $event,
                'payload' => $payload,
                'status_code' => null,
                'response' => null,
                'error' => 'Webhook or company is inactive.',
                'attempted_at' => now(),
            ]);
        }

        $resolution = $this->urlValidator->resolveAndValidateForDelivery($webhook->url);
        if (
            $resolution['error'] !== null
            || $resolution['host'] === null
            || $resolution['port'] === null
            || $resolution['ip'] === null
        ) {
            $webhook->forceFill([
                'last_triggered_at' => now(),
                'failure_count' => $webhook->failure_count + 1,
            ])->save();

            return WebhookDelivery::create([
                'webhook_id' => $webhook->id,
                'event' => $event,
                'payload' => $payload,
                'status_code' => null,
                'response' => null,
                'error' => $resolution['error'] ?? 'Webhook destination could not be resolved safely.',
                'attempted_at' => now(),
            ]);
        }

        $resolveEntry = $this->formatCurlResolveEntry(
            $resolution['host'],
            $resolution['port'],
            $resolution['ip'],
        );

        if (! $this->supportsPinnedResolution() || $resolveEntry === '') {
            $webhook->forceFill([
                'last_triggered_at' => now(),
                'failure_count' => $webhook->failure_count + 1,
            ])->save();

            return WebhookDelivery::create([
                'webhook_id' => $webhook->id,
                'event' => $event,
                'payload' => $payload,
                'status_code' => null,
                'response' => null,
                'error' => 'Webhook destination IP pinning is unavailable.',
                'attempted_at' => now(),
            ]);
        }

        $body = json_encode(['event' => $event, 'data' => $payload], JSON_UNESCAPED_UNICODE);
        $signature = 'sha256='.hash_hmac('sha256', $body, $webhook->secret);

        $statusCode = null;
        $responseText = null;
        $error = null;

        try {
            $curlOptions = [
                CURLOPT_RESOLVE => [$resolveEntry],
            ];

            $response = Http::timeout(5)
                ->connectTimeout(3)
                ->withOptions([
                    'allow_redirects' => false,
                    'verify' => true,
                    'curl' => $curlOptions,
                ])
                ->withHeaders(['X-ASAB-Signature' => $signature, 'X-ASAB-Event' => $event])
                ->withBody($body, 'application/json')
                ->post($webhook->url);
            $statusCode = $response->status();
            if ($statusCode >= 300 && $statusCode < 400) {
                $error = 'Outbound webhook redirects are not allowed.';
            } else {
                $responseText = $this->redactText(Str::limit($response->body(), 500));
            }
        } catch (\Throwable $e) {
            $error = $this->redactText(Str::limit($e->getMessage(), 300));
            Log::warning('Webhook delivery failed', ['webhook_id' => $webhook->id, 'event' => $event]);
        }

        $ok = $statusCode !== null && $statusCode >= 200 && $statusCode < 300;
        $webhook->forceFill([
            'last_triggered_at' => now(),
            'failure_count' => $ok ? 0 : $webhook->failure_count + 1,
        ])->save();

        return WebhookDelivery::create([
            'webhook_id' => $webhook->id,
            'event' => $event,
            'payload' => $payload,
            'status_code' => $statusCode,
            'response' => $responseText,
            'error' => $error,
            'attempted_at' => now(),
        ]);
    }

    protected function supportsPinnedResolution(): bool
    {
        return defined('CURLOPT_RESOLVE') && function_exists('curl_init');
    }

    private function formatCurlResolveEntry(string $host, int $port, string $ip): string
    {
        $formattedHost = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            ? "[{$host}]"
            : $host;
        $formattedIp = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            ? "[{$ip}]"
            : $ip;

        return "{$formattedHost}:{$port}:{$formattedIp}";
    }

    private function redactText(?string $text): ?string
    {
        if ($text === null || $text === '') {
            return $text;
        }

        $patterns = [
            '/\b(Bearer|Basic)\s+[A-Za-z0-9\-._~+\/]+=*/i' => '$1 [REDACTED]',
            '/\b(whsec|asab_live)_[A-Za-z0-9]+/i' => '$1_[REDACTED]',
            '/("(?:secret|token|password|api_key|apiKey|authorization)"\s*:\s*")[^"]*(")/i' => '$1[REDACTED]$2',
            '/(https?:\/\/)[^@\s\/]+@/i' => '$1[REDACTED]@',
        ];

        return preg_replace(array_keys($patterns), array_values($patterns), $text) ?? $text;
    }

    /** @return array<string, mixed> */
    public function present(Webhook $w): array
    {
        return [
            'id' => $w->id,
            'url' => $w->url,
            'events' => $w->events ?? [],
            'secret_prefix' => $w->secret_prefix,
            'isActive' => (bool) $w->is_active,
            'description' => $w->description,
            'lastTriggeredAt' => optional($w->last_triggered_at)->toIso8601String(),
            'failureCount' => $w->failure_count,
        ];
    }
}
