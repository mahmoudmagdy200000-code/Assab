<?php

namespace Modules\FixedAssets\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MigrateFixedAssetsPrivateStorageCommand extends Command
{
    public const MANIFEST_DIR = 'fixed-assets-migration/manifests';

    public const BACKUP_DIR = 'fixed-assets-migration/backups';

    /** @var array<int, string> */
    private const MANAGED_ROOTS = [
        'fixed-assets',
        'brand-owner/asset-overview',
    ];

    protected $signature = 'fixed-assets:migrate-private-storage
        {--dry-run : Preview files without moving, backing up, restoring, or deleting anything}
        {--rollback : Verify/restore migrated entries in private storage from manifest backup without reopening public access}
        {--manifest= : Specific manifest batch ID to use during --rollback}';

    protected $description = 'Idempotently migrate Fixed Assets & Asset Overview export files from public storage to private (local) storage with durable pre-delete manifests, verified backups, completion guarantees, and non-public rollback.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if ((bool) $this->option('rollback')) {
            return $this->handleSafeRollback($dryRun);
        }

        return $this->handleForwardMigration($dryRun);
    }

    private function handleForwardMigration(bool $dryRun): int
    {
        $publicDisk = Storage::disk('public');
        $localDisk = Storage::disk('local');

        $files = $this->scanManagedPublicFiles($publicDisk);

        $batchId = now()->format('YmdHis').'-'.Str::lower(Str::random(8));
        $manifestPath = self::MANIFEST_DIR."/{$batchId}.json";
        $entries = [];
        $moved = 0;
        $deduped = 0;
        $conflicts = 0;
        $failures = 0;

        if (! $dryRun && $files !== []) {
            $initialManifest = $this->buildManifest($batchId, 'in_progress', $moved, $deduped, $conflicts, $failures, [], $entries);
            if (! $this->persistManifestAndLatest($localDisk, $manifestPath, $batchId, $initialManifest)) {
                $this->error('MANIFEST_FAILED: Could not persist/verify initial migration manifest before modifying public storage.');

                return self::FAILURE;
            }
        }

        foreach ($files as $path) {
            $sourceHash = $this->sha256($publicDisk->readStream($path));
            if ($sourceHash === null) {
                $this->error("INCOMPLETE: Could not read public:{$path}");
                $entries[] = ['path' => $path, 'status' => 'read_failed'];
                $failures++;

                continue;
            }

            $size = (int) $publicDisk->size($path);
            $backupPath = self::BACKUP_DIR."/{$batchId}/{$path}";

            if ($localDisk->exists($path)) {
                $localHash = $this->sha256($localDisk->readStream($path));
                if ($localHash !== $sourceHash) {
                    $this->error("CONFLICT: Hash mismatch for {$path} between public and local; skipping.");
                    $entries[] = [
                        'path' => $path,
                        'status' => 'conflict',
                        'public_sha256' => $sourceHash,
                        'local_sha256' => $localHash,
                    ];
                    $conflicts++;

                    if (! $dryRun) {
                        $inProgress = $this->buildManifest($batchId, 'in_progress', $moved, $deduped, $conflicts, $failures, [], $entries);
                        if (! $this->persistManifestAndLatest($localDisk, $manifestPath, $batchId, $inProgress)) {
                            $this->error('MANIFEST_FAILED: Could not persist conflict record.');

                            return self::FAILURE;
                        }
                    }

                    continue;
                }

                if ($dryRun) {
                    $this->line("[DRY-RUN] DEDUPE public:{$path} (already verified in local)");
                    $deduped++;

                    continue;
                }

                if (! $this->writeVerifiedCopy($localDisk, $path, $localDisk, $backupPath, $sourceHash)) {
                    $this->error("BACKUP_FAILED: Could not record verified private backup for {$path}");
                    $entries[] = ['path' => $path, 'status' => 'backup_failed', 'sha256' => $sourceHash];
                    $failures++;

                    continue;
                }

                $entryIndex = count($entries);
                $entries[] = [
                    'path' => $path,
                    'status' => 'copied_pending_delete',
                    'sha256' => $sourceHash,
                    'size' => $size,
                    'backup_path' => $backupPath,
                    'previously_existed_in_local' => true,
                ];

                $preDeleteManifest = $this->buildManifest($batchId, 'in_progress', $moved, $deduped, $conflicts, $failures, [], $entries);
                if (! $this->persistManifestAndLatest($localDisk, $manifestPath, $batchId, $preDeleteManifest)) {
                    $this->error("MANIFEST_FAILED: Could not persist/verify manifest before deleting public:{$path}; aborting without deleting original.");

                    return self::FAILURE;
                }

                if (! $this->deleteAndVerifyAbsent($publicDisk, $path)) {
                    $this->error("DELETE_FAILED: Could not delete public:{$path} or file still exists.");
                    $entries[$entryIndex]['status'] = 'delete_failed';
                    $failures++;
                    $this->persistManifestAndLatest($localDisk, $manifestPath, $batchId, $this->buildManifest($batchId, 'in_progress', $moved, $deduped, $conflicts, $failures, [], $entries));

                    continue;
                }

                $entries[$entryIndex]['status'] = 'deduped';
                $deduped++;
                if (! $this->persistManifestAndLatest($localDisk, $manifestPath, $batchId, $this->buildManifest($batchId, 'in_progress', $moved, $deduped, $conflicts, $failures, [], $entries))) {
                    $this->error("MANIFEST_FAILED: Could not persist post-delete manifest after deduping {$path}.");

                    return self::FAILURE;
                }

                continue;
            }

            if ($dryRun) {
                $this->line("[DRY-RUN] MOVE public:{$path} -> local:{$path}");
                $moved++;

                continue;
            }

            if (! $this->writeVerifiedCopy($publicDisk, $path, $localDisk, $backupPath, $sourceHash)) {
                $this->error("BACKUP_FAILED: Could not write verified backup for {$path}");
                $entries[] = ['path' => $path, 'status' => 'backup_failed', 'sha256' => $sourceHash];
                $failures++;

                continue;
            }

            if (! $this->writeVerifiedCopy($publicDisk, $path, $localDisk, $path, $sourceHash)) {
                $this->error("COPY_FAILED: Could not write/verify local:{$path}; preserving public source.");
                $entries[] = ['path' => $path, 'status' => 'copy_failed', 'sha256' => $sourceHash, 'backup_path' => $backupPath];
                $failures++;

                continue;
            }

            $entryIndex = count($entries);
            $entries[] = [
                'path' => $path,
                'status' => 'copied_pending_delete',
                'sha256' => $sourceHash,
                'size' => $size,
                'backup_path' => $backupPath,
                'previously_existed_in_local' => false,
            ];

            // Persist & verify durable manifest + latest.json BEFORE deleting public original.
            $preDeleteManifest = $this->buildManifest($batchId, 'in_progress', $moved, $deduped, $conflicts, $failures, [], $entries);
            if (! $this->persistManifestAndLatest($localDisk, $manifestPath, $batchId, $preDeleteManifest)) {
                $this->error("MANIFEST_FAILED: Could not persist/verify manifest before deleting public:{$path}; preserving public original.");

                return self::FAILURE;
            }

            if (! $this->deleteAndVerifyAbsent($publicDisk, $path)) {
                $this->error("DELETE_FAILED: Could not delete public:{$path} or file still exists.");
                $entries[$entryIndex]['status'] = 'delete_failed';
                $failures++;
                $this->persistManifestAndLatest($localDisk, $manifestPath, $batchId, $this->buildManifest($batchId, 'in_progress', $moved, $deduped, $conflicts, $failures, [], $entries));

                continue;
            }

            $entries[$entryIndex]['status'] = 'moved';
            $moved++;
            if (! $this->persistManifestAndLatest($localDisk, $manifestPath, $batchId, $this->buildManifest($batchId, 'in_progress', $moved, $deduped, $conflicts, $failures, [], $entries))) {
                $this->error("MANIFEST_FAILED: Could not persist post-delete manifest after moving {$path}.");

                return self::FAILURE;
            }
        }

        if ($dryRun) {
            $this->info(sprintf('Dry-run complete: moved=%d deduped=%d conflicts=%d failures=%d', $moved, $deduped, $conflicts, $failures));

            return ($conflicts > 0 || $failures > 0) ? self::FAILURE : self::SUCCESS;
        }

        if ($conflicts === 0 && $failures === 0) {
            foreach (self::MANAGED_ROOTS as $root) {
                $this->pruneEmptyDirectories($publicDisk, $root);
            }
        }

        $residual = $this->scanManagedPublicFiles($publicDisk);
        $complete = ($conflicts === 0 && $failures === 0 && count($residual) === 0);

        if ($entries !== [] || ! $complete) {
            $finalManifest = $this->buildManifest(
                $batchId,
                $complete ? 'completed' : 'incomplete',
                $moved,
                $deduped,
                $conflicts,
                $failures,
                $residual,
                $entries,
            );
            if (! $this->persistManifestAndLatest($localDisk, $manifestPath, $batchId, $finalManifest)) {
                $this->error('MANIFEST_FAILED: Could not persist/verify final migration manifest.');

                return self::FAILURE;
            }
        }

        if (! $complete) {
            $this->error(sprintf(
                'Migration incomplete: moved=%d deduped=%d conflicts=%d failures=%d residual_public=%d',
                $moved,
                $deduped,
                $conflicts,
                $failures,
                count($residual),
            ));

            return self::FAILURE;
        }

        $this->info(sprintf('Migration complete: moved=%d deduped=%d conflicts=0 failures=0 residual_public=0', $moved, $deduped));

        return self::SUCCESS;
    }

    /**
     * Safe private rollback: NEVER copies files to public storage and NEVER touches
     * previously private or newly created files. When --dry-run is passed, performs
     * read-only verification without mutating any storage or manifest.
     */
    private function handleSafeRollback(bool $dryRun): int
    {
        $localDisk = Storage::disk('local');
        $publicDisk = Storage::disk('public');

        $manifestArg = $this->option('manifest');
        if (is_string($manifestArg) && $manifestArg !== '') {
            $manifestPath = str_ends_with($manifestArg, '.json')
                ? $manifestArg
                : self::MANIFEST_DIR."/{$manifestArg}.json";
        } else {
            $latestRaw = $localDisk->exists(self::MANIFEST_DIR.'/latest.json')
                ? $localDisk->get(self::MANIFEST_DIR.'/latest.json')
                : null;
            $latest = is_string($latestRaw) ? json_decode($latestRaw, true) : null;
            $manifestPath = is_array($latest) ? ($latest['manifest_path'] ?? null) : null;
        }

        if (! is_string($manifestPath) || ! $localDisk->exists($manifestPath)) {
            $this->error('ROLLBACK_ABORTED: No valid private migration manifest found.');

            return self::FAILURE;
        }

        $manifest = json_decode((string) $localDisk->get($manifestPath), true);
        if (! is_array($manifest) || ! isset($manifest['entries']) || ! is_array($manifest['entries'])) {
            $this->error('ROLLBACK_ABORTED: Migration manifest is invalid.');

            return self::FAILURE;
        }

        $verified = 0;
        $restored = 0;
        $errors = 0;

        foreach ($manifest['entries'] as $entry) {
            $status = $entry['status'] ?? '';
            if (! in_array($status, ['moved', 'deduped', 'copied_pending_delete', 'delete_failed'], true)) {
                continue;
            }

            $path = (string) ($entry['path'] ?? '');
            $expectedHash = (string) ($entry['sha256'] ?? '');
            $backupPath = (string) ($entry['backup_path'] ?? '');

            if ($path === '' || $expectedHash === '') {
                $errors++;

                continue;
            }

            if ($localDisk->exists($path) && $this->sha256($localDisk->readStream($path)) === $expectedHash) {
                $verified++;

                continue;
            }

            if ($backupPath === '' || ! $localDisk->exists($backupPath)) {
                $this->error("ROLLBACK_ERROR: Backup missing for {$path}");
                $errors++;

                continue;
            }

            $backupHash = $this->sha256($localDisk->readStream($backupPath));
            if ($backupHash !== $expectedHash) {
                $this->error("ROLLBACK_ERROR: Backup SHA-256 mismatch for {$path}");
                $errors++;

                continue;
            }

            if ($dryRun) {
                $this->line("[DRY-RUN] RESTORE local:{$backupPath} -> local:{$path}");
                $restored++;

                continue;
            }

            if (! $this->writeVerifiedCopy($localDisk, $backupPath, $localDisk, $path, $expectedHash)) {
                $this->error("ROLLBACK_ERROR: Failed restoring {$path} into private storage.");
                $errors++;

                continue;
            }

            $restored++;
        }

        $residualPublic = $this->scanManagedPublicFiles($publicDisk);
        if ($residualPublic !== []) {
            $this->error('ROLLBACK_WARNING: Residual public managed files detected; public exposure remains unsafe.');
            $errors++;
        }

        if ($dryRun) {
            $this->info(sprintf(
                'Dry-run safe rollback: verified=%d would_restore=%d errors=%d residual_public=%d',
                $verified,
                $restored,
                $errors,
                count($residualPublic),
            ));

            return $errors > 0 ? self::FAILURE : self::SUCCESS;
        }

        $manifest['rolled_back_at'] = now()->toIso8601String();
        $manifest['rollback_verified'] = $verified;
        $manifest['rollback_restored'] = $restored;
        $manifest['rollback_errors'] = $errors;

        if (! $this->writeVerifiedJson($localDisk, $manifestPath, $manifest)) {
            $this->error('MANIFEST_FAILED: Could not persist rollback audit state.');

            return self::FAILURE;
        }

        if ($errors > 0) {
            return self::FAILURE;
        }

        $this->info(sprintf(
            'Safe private rollback complete (public access kept closed): verified=%d restored=%d residual_public=0',
            $verified,
            $restored,
        ));

        return self::SUCCESS;
    }

    /** @return array<int, string> */
    private function scanManagedPublicFiles($publicDisk): array
    {
        $collected = [];
        foreach (self::MANAGED_ROOTS as $root) {
            $prefix = $root.'/';
            foreach ($publicDisk->allFiles($root) as $path) {
                if (
                    str_starts_with($path, $prefix)
                    && ! str_contains($path, '..')
                    && ! str_contains($path, '\\')
                    && ! str_contains($path, "\0")
                ) {
                    $collected[] = $path;
                }
            }
        }
        $collected = array_values(array_unique($collected));
        sort($collected);

        return $collected;
    }

    private function buildManifest(
        string $batchId,
        string $status,
        int $moved,
        int $deduped,
        int $conflicts,
        int $failures,
        array $residual,
        array $entries,
    ): array {
        return [
            'batch_id' => $batchId,
            'status' => $status,
            'migrated_at' => now()->toIso8601String(),
            'moved' => $moved,
            'deduped' => $deduped,
            'conflicts' => $conflicts,
            'failures' => $failures,
            'residual_public_files' => $residual,
            'entries' => $entries,
        ];
    }

    private function persistManifestAndLatest($localDisk, string $manifestPath, string $batchId, array $manifest): bool
    {
        if (! $this->writeVerifiedJson($localDisk, $manifestPath, $manifest)) {
            return false;
        }

        return $this->writeVerifiedJson($localDisk, self::MANIFEST_DIR.'/latest.json', [
            'batch_id' => $batchId,
            'manifest_path' => $manifestPath,
            'status' => $manifest['status'],
            'updated_at' => now()->toIso8601String(),
        ]);
    }

    private function writeVerifiedJson($disk, string $path, array $payload): bool
    {
        $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (! is_string($encoded) || $encoded === '') {
            return false;
        }

        $expectedHash = hash('sha256', $encoded);
        $written = $disk->put($path, $encoded);
        if ($written !== true || ! $disk->exists($path)) {
            return false;
        }

        $readBack = $disk->get($path);
        if (! is_string($readBack) || hash('sha256', $readBack) !== $expectedHash) {
            return false;
        }

        $decoded = json_decode($readBack, true);

        return is_array($decoded);
    }

    private function writeVerifiedCopy($sourceDisk, string $sourcePath, $targetDisk, string $targetPath, string $expectedHash): bool
    {
        $stream = $sourceDisk->readStream($sourcePath);
        if (! is_resource($stream)) {
            return false;
        }

        $written = $targetDisk->writeStream($targetPath, $stream);
        if (is_resource($stream)) {
            fclose($stream);
        }

        if ($written !== true || ! $targetDisk->exists($targetPath)) {
            return false;
        }

        return $this->sha256($targetDisk->readStream($targetPath)) === $expectedHash;
    }

    private function deleteAndVerifyAbsent($disk, string $path): bool
    {
        $deleted = $disk->delete($path);

        return $deleted === true && ! $disk->exists($path);
    }

    private function sha256(mixed $stream): ?string
    {
        if (! is_resource($stream)) {
            return null;
        }

        try {
            $ctx = hash_init('sha256');
            hash_update_stream($ctx, $stream);

            return hash_final($ctx);
        } finally {
            fclose($stream);
        }
    }

    private function pruneEmptyDirectories($disk, string $root): void
    {
        $dirs = $disk->allDirectories($root);
        rsort($dirs);
        foreach ($dirs as $dir) {
            if ($disk->allFiles($dir) === [] && $disk->allDirectories($dir) === []) {
                $disk->deleteDirectory($dir);
            }
        }
        if ($disk->exists($root) && $disk->allFiles($root) === [] && $disk->allDirectories($root) === []) {
            $disk->deleteDirectory($root);
        }
    }
}
