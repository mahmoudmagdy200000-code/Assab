<?php

namespace Modules\FixedAssets\Services;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Modules\FixedAssets\Models\FixedAsset;

class FixedAssetMediaService
{
    public const ROOT_PREFIX = 'fixed-assets/';

    /**
     * Explicit allowlist of non-sensitive display-media directories.
     * Sensitive documents (invoices, modification_doc, handover-evidence,
     * handover, documentation_photo, visual_evidence, reports, signatures,
     * and brand-owner/asset-overview exports) are NEVER allowlisted here and
     * MUST use authenticated, resource-scoped endpoints.
     */
    private const DISPLAY_MEDIA_PREFIXES = [
        'fixed-assets/assets/',
        'fixed-assets/receipts/',
        'fixed-assets/handover-qr/',
    ];

    private const LEGACY_BRANCH_UPLOADS_PREFIX = 'fixed-assets/branch-uploads/';

    public static function resolveDisk(?string $path): ?string
    {
        $normalized = self::normalizeFixedAssetPath($path);
        if ($normalized === null) {
            return null;
        }

        return self::resolveExistingDisk($normalized);
    }

    public static function resolveExistingDisk(string $relativePath): ?string
    {
        if ($relativePath === '' || str_contains($relativePath, '..') || str_contains($relativePath, '\\') || str_contains($relativePath, "\0")) {
            return null;
        }

        foreach (['local', 'public'] as $diskName) {
            if (Storage::disk($diskName)->exists($relativePath)) {
                return $diskName;
            }
        }

        return null;
    }

    public static function isFixedAssetPath(?string $path): bool
    {
        return self::normalizeFixedAssetPath($path) !== null;
    }

    public static function isDisplayMediaPath(string $normalizedPath): bool
    {
        foreach (self::DISPLAY_MEDIA_PREFIXES as $prefix) {
            if (str_starts_with($normalizedPath, $prefix)) {
                return true;
            }
        }

        // Legacy branch-uploads holds both asset photos and invoices.
        // Allow ONLY if the path is explicitly registered as a FixedAsset display image.
        if (str_starts_with($normalizedPath, self::LEGACY_BRANCH_UPLOADS_PREFIX)) {
            return FixedAsset::query()->where('image', $normalizedPath)->exists();
        }

        return false;
    }

    public static function displayUrl(?string $path, int $ttlMinutes = 60): string
    {
        if (! $path) {
            return '';
        }

        $trimmed = trim($path);
        if ($trimmed === '') {
            return '';
        }

        // Legacy absolute URLs pointing to /storage/fixed-assets/... or /storage/brand-owner/asset-overview/...
        // MUST pass through the exact same media classification policy and never bypass as raw public URLs.
        if (preg_match('#^https?://#i', $trimmed) === 1) {
            $extracted = self::extractLegacyStorageRelativePath($trimmed);
            if ($extracted === null) {
                return $trimmed;
            }
            $trimmed = $extracted;
        }

        $clean = ltrim($trimmed, '/');
        if (str_starts_with($clean, 'public/storage/')) {
            $clean = substr($clean, strlen('public/storage/'));
        } elseif (str_starts_with($clean, 'storage/')) {
            $clean = substr($clean, strlen('storage/'));
        }

        if (str_starts_with($clean, 'brand-owner/asset-overview/')) {
            return '';
        }

        if (! str_starts_with($clean, self::ROOT_PREFIX)) {
            return asset('storage/'.$clean);
        }

        $normalized = self::normalizeFixedAssetPath($clean);
        if ($normalized === null || ! self::isDisplayMediaPath($normalized)) {
            return '';
        }

        $token = rtrim(strtr(base64_encode($normalized), '+/', '-_'), '=');
        $routeName = Route::has('apilocale.fixed-assets.media')
            ? 'apilocale.fixed-assets.media'
            : 'api.fixed-assets.media';

        return URL::temporarySignedRoute(
            $routeName,
            now()->addMinutes($ttlMinutes),
            ['token' => $token],
        );
    }

    public static function signedUrl(?string $path, int $ttlMinutes = 60): string
    {
        return self::displayUrl($path, $ttlMinutes);
    }

    public static function decodeDisplayToken(string $token): ?string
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
        if ($normalized === null || ! self::isDisplayMediaPath($normalized)) {
            return null;
        }

        return $normalized;
    }

    public static function decodeToken(string $token): ?string
    {
        return self::decodeDisplayToken($token);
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

    private static function extractLegacyStorageRelativePath(string $url): ?string
    {
        $urlPath = parse_url($url, PHP_URL_PATH);
        if (! is_string($urlPath) || $urlPath === '') {
            return null;
        }

        $decodedPath = preg_replace('#/+#', '/', rawurldecode($urlPath)) ?? rawurldecode($urlPath);
        $lowerPath = strtolower($decodedPath);
        foreach (['/public/storage/', '/storage/'] as $marker) {
            $pos = strpos($lowerPath, $marker);
            if ($pos !== false) {
                $relative = ltrim(substr($decodedPath, $pos + strlen($marker)), '/');
                $lowerRelative = strtolower($relative);
                if (str_starts_with($lowerRelative, self::ROOT_PREFIX) || str_starts_with($lowerRelative, 'brand-owner/asset-overview/')) {
                    return $relative;
                }
            }
        }

        return null;
    }
}
