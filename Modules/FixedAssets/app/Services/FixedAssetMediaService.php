<?php

namespace Modules\FixedAssets\Services;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

class FixedAssetMediaService
{
    public const ROOT_PREFIX = 'fixed-assets/';

    /**
     * Sensitive evidence/document directories that must NEVER be served via
     * unauthenticated signed URLs — they require Sanctum + tenant/branch/brand checks.
     */
    private const RESTRICTED_PREFIXES = [
        'fixed-assets/handover-evidence/',
        'fixed-assets/modification_doc/',
    ];

    public static function resolveDisk(?string $path): ?string
    {
        $normalized = self::normalizeFixedAssetPath($path);
        if ($normalized === null) {
            return null;
        }

        foreach (['local', 'public'] as $diskName) {
            if (Storage::disk($diskName)->exists($normalized)) {
                return $diskName;
            }
        }

        return null;
    }

    public static function isFixedAssetPath(?string $path): bool
    {
        return self::normalizeFixedAssetPath($path) !== null;
    }

    public static function isRestrictedEvidencePath(string $normalizedPath): bool
    {
        foreach (self::RESTRICTED_PREFIXES as $prefix) {
            if (str_starts_with($normalizedPath, $prefix)) {
                return true;
            }
        }

        return false;
    }

    public static function signedUrl(?string $path, int $ttlMinutes = 60): string
    {
        if (! $path) {
            return '';
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        $clean = ltrim($path, '/');
        if (! str_starts_with($clean, self::ROOT_PREFIX)) {
            return asset('storage/'.$clean);
        }

        $normalized = self::normalizeFixedAssetPath($clean);
        if ($normalized === null || self::isRestrictedEvidencePath($normalized)) {
            return '';
        }

        $token = rtrim(strtr(base64_encode($normalized), '+/', '-_'), '=');

        $routeName = \Illuminate\Support\Facades\Route::has('apilocale.fixed-assets.media')
            ? 'apilocale.fixed-assets.media'
            : 'api.fixed-assets.media';

        return URL::temporarySignedRoute(
            $routeName,
            now()->addMinutes($ttlMinutes),
            ['token' => $token],
        );
    }

    public static function decodeToken(string $token): ?string
    {
        $padded = strtr($token, '-_', '+/');
        $mod = strlen($padded) % 4;
        if ($mod !== 0) {
            $padded .= str_repeat('=', 4 - $mod);
        }

        $decoded = base64_decode($padded, true);
        if ($decoded === false) {
            return null;
        }

        $normalized = self::normalizeFixedAssetPath($decoded);
        if ($normalized === null || self::isRestrictedEvidencePath($normalized)) {
            return null;
        }

        return $normalized;
    }

    public static function normalizeFixedAssetPath(?string $path): ?string
    {
        if (! is_string($path) || $path === '') {
            return null;
        }

        $clean = ltrim($path, '/');
        if (
            ! str_starts_with($clean, self::ROOT_PREFIX)
            || str_contains($clean, '..')
            || str_contains($clean, '\\')
            || str_contains($clean, "\0")
        ) {
            return null;
        }

        return $clean;
    }
}
