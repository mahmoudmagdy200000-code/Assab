<?php

namespace Modules\Admin\Services;

/**
 * Validates outbound webhook URLs and resolved IP addresses against SSRF,
 * non-HTTPS schemes, embedded credentials, internal hostnames, and private/reserved IPs.
 */
class OutboundWebhookUrlValidator
{
    /** @var (callable(string): array<int, string>)|null */
    private $dnsResolver = null;

    public function setDnsResolver(?callable $resolver): void
    {
        $this->dnsResolver = $resolver;
    }

    /**
     * Validate URL structure and static host/IP rules (safe for registration/update).
     *
     * @return string|null Error message if invalid, or null if valid.
     */
    public function validateForRegistration(string $url): ?string
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts)) {
            return 'Webhook URL is malformed.';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'https') {
            return 'Webhook URL must use the HTTPS scheme.';
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'Webhook URL must not contain embedded credentials.';
        }

        $rawHost = (string) ($parts['host'] ?? '');
        if ($rawHost === '') {
            return 'Webhook URL must include a valid host.';
        }

        $host = $this->normalizeHost($rawHost);
        if ($this->isBlockedHostname($host)) {
            return 'Webhook destination host is not allowed.';
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false && ! $this->isPublicIp($host)) {
            return 'Webhook destination IP address is not allowed.';
        }

        return null;
    }

    /**
     * Validate URL and resolve DNS to ensure no private/reserved IPs (prevents DNS rebinding).
     *
     * @return string|null Error message if blocked, or null if safe to deliver.
     */
    public function validateForDelivery(string $url): ?string
    {
        return $this->resolveAndValidateForDelivery($url)['error'];
    }

    /**
     * Validate URL and resolve DNS once, returning either an error or the pinned connection target.
     *
     * @return array{error: string|null, host: string|null, port: int|null, ip: string|null, ips: array<int, string>}
     */
    public function resolveAndValidateForDelivery(string $url): array
    {
        $staticError = $this->validateForRegistration($url);
        if ($staticError !== null) {
            return [
                'error' => $staticError,
                'host' => null,
                'port' => null,
                'ip' => null,
                'ips' => [],
            ];
        }

        $parts = parse_url(trim($url));
        $host = $this->normalizeHost((string) ($parts['host'] ?? ''));
        $port = isset($parts['port']) ? (int) $parts['port'] : 443;

        if ($port < 1 || $port > 65535) {
            return [
                'error' => 'Webhook URL port is invalid.',
                'host' => null,
                'port' => null,
                'ip' => null,
                'ips' => [],
            ];
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (! $this->isPublicIp($host)) {
                return [
                    'error' => 'Webhook destination IP address is not allowed.',
                    'host' => null,
                    'port' => null,
                    'ip' => null,
                    'ips' => [],
                ];
            }

            return [
                'error' => null,
                'host' => $host,
                'port' => $port,
                'ip' => $host,
                'ips' => [$host],
            ];
        }

        $ips = $this->resolveHostIps($host);
        if ($ips === []) {
            return [
                'error' => 'Webhook destination host could not be resolved safely.',
                'host' => null,
                'port' => null,
                'ip' => null,
                'ips' => [],
            ];
        }

        foreach ($ips as $ip) {
            if (! $this->isPublicIp($ip)) {
                return [
                    'error' => 'Webhook destination resolves to a prohibited network address.',
                    'host' => null,
                    'port' => null,
                    'ip' => null,
                    'ips' => [],
                ];
            }
        }

        return [
            'error' => null,
            'host' => $host,
            'port' => $port,
            'ip' => $ips[0],
            'ips' => $ips,
        ];
    }

    /** @return array<int, string> */
    private function resolveHostIps(string $host): array
    {
        if ($this->dnsResolver !== null) {
            return array_values(array_filter(
                (array) ($this->dnsResolver)($host),
                fn ($ip) => is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false,
            ));
        }

        $ips = [];
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = array_merge($ips, $v4);
        }

        if (function_exists('dns_get_record')) {
            $v6 = @dns_get_record($host, DNS_AAAA);
            if (is_array($v6)) {
                foreach ($v6 as $record) {
                    if (! empty($record['ipv6']) && is_string($record['ipv6'])) {
                        $ips[] = $record['ipv6'];
                    }
                }
            }
        }

        return array_values(array_unique($ips));
    }

    private function normalizeHost(string $host): string
    {
        $host = strtolower(rtrim(trim($host), '.'));
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }

        return $host;
    }

    private function isBlockedHostname(string $host): bool
    {
        if (in_array($host, ['localhost', 'localhost.localdomain', 'metadata.google.internal', 'metadata'], true)) {
            return true;
        }

        foreach (['.localhost', '.local', '.internal', '.localdomain', '.home.arpa'] as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }

        return false;
    }

    private function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        // Explicit check for CGNAT (100.64.0.0/10) and IPv4-mapped IPv6 addresses.
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($ip);
            if ($long === false) {
                return false;
            }
            // 100.64.0.0/10 => 100.64.0.0 - 100.127.255.255
            if (($long & 0xFFC00000) === 0x64400000) {
                return false;
            }
        }

        if (str_starts_with(strtolower($ip), '::ffff:')) {
            $mapped = substr($ip, 7);
            if (filter_var($mapped, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                return $this->isPublicIp($mapped);
            }
        }

        return true;
    }
}
