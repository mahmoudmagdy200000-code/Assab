<?php

namespace Modules\BrandOwner\Services;

use Modules\BrandOwner\Models\BrandOwnerReportExport;
use Illuminate\Support\Facades\Storage;

/**
 * Dry-run-by-default migration helper for legacy public report files.
 * The source is deleted only after a private copy has been SHA-256 verified.
 */
class BrandOwnerReportExportStorageMigration
{
    private const MANAGED_PREFIXES = [
        'brand-owner/reports/',
        'brand-owner/financial-reports/',
    ];

    /** @return array<string, mixed> */
    public function migrateOne(BrandOwnerReportExport $export, bool $commit = false): array
    {
        $path = $export->file_path;
        $params = $export->params;
        $scope = is_array($params) ? ($params[BrandOwnerReportExport::ACCESS_SCOPE_KEY] ?? null) : null;
        $scopeVerified = is_array($scope)
            && is_array($scope['branch_ids'] ?? null)
            && $scope['branch_ids'] !== []
            && (($scope['brand_ids'] ?? null) === null
                || (is_array($scope['brand_ids']) && $scope['brand_ids'] !== []));

        $metadata = [
            'export_id' => $export->getKey(),
            'owner_id' => $export->brand_owner_id,
            'path' => $path,
            'tenant_scope_verified' => $scopeVerified,
        ];

        if (! $export->brand_owner_id || ! $this->isManagedPath($path)) {
            return $metadata + ['status' => 'skipped_unmanaged_or_missing_owner'];
        }

        $public = Storage::disk('public');
        $private = Storage::disk('local');
        $publicExists = $public->exists($path);
        $privateExists = $private->exists($path);

        if (! $publicExists) {
            return $metadata + ['status' => $privateExists ? 'already_private' : 'missing_both'];
        }

        $source = $public->get($path);
        if (! is_string($source)) {
            return $metadata + ['status' => 'source_read_failed'];
        }
        $sourceHash = hash('sha256', $source);

        if ($privateExists) {
            $destination = $private->get($path);
            if (! is_string($destination) || ! hash_equals($sourceHash, hash('sha256', $destination))) {
                return $metadata + ['status' => 'hash_conflict', 'source_sha256' => $sourceHash];
            }
        } elseif (! $commit) {
            return $metadata + ['status' => 'would_copy', 'source_sha256' => $sourceHash];
        } else {
            if (! $private->put($path, $source)) {
                return $metadata + ['status' => 'private_write_failed', 'source_sha256' => $sourceHash];
            }

            $destination = $private->get($path);
            if (! is_string($destination) || ! hash_equals($sourceHash, hash('sha256', $destination))) {
                $private->delete($path);

                return $metadata + ['status' => 'private_verify_failed', 'source_sha256' => $sourceHash];
            }
        }

        if (! $commit) {
            return $metadata + ['status' => 'would_remove_public', 'source_sha256' => $sourceHash];
        }

        if (! $public->delete($path) || $public->exists($path)) {
            return $metadata + ['status' => 'public_delete_failed', 'source_sha256' => $sourceHash];
        }

        return $metadata + [
            'status' => 'migrated',
            'source_sha256' => $sourceHash,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function run(bool $commit = false): array
    {
        return BrandOwnerReportExport::withTrashed()
            ->orderBy('id')
            ->get()
            ->map(fn (BrandOwnerReportExport $export) => $this->migrateOne($export, $commit))
            ->all();
    }

    private function isManagedPath(?string $path): bool
    {
        if (! is_string($path) || str_contains($path, '..') || str_contains($path, '\\')) {
            return false;
        }

        foreach (self::MANAGED_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
