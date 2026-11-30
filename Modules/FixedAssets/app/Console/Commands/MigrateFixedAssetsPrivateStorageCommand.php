<?php

namespace Modules\FixedAssets\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MigrateFixedAssetsPrivateStorageCommand extends Command
{
    public const MANIFEST_DIR = 'fixed-assets-migration/manifests';

    public const BACKUP_DIR = 'fixed-assets-migration/backups';

    protected $signature = 'fixed-assets:migrate-private-storage
        {--dry-run : Preview files without moving, backing up, or deleting anything}
        {--rollback : Verify/restore migrated entries in private storage from manifest backup without reopening public access}
        {--manifest= : Specific manifest batch ID to use during --rollback}';

    protected $description = 'Idempotently migrate Fixed Assets files from public storage to private (local) storage with manifest, verified private backups, completion guarantees, and non-public rollback.';

    public function handle(): int
    {
        if ((bool) $this->option('rollback')) {
            return $this->handleSafeRollback();
        }

        return $this->handleForwardMigration((bool) $this->option('dry-run'));
    }

    private function handleForwardMigration(bool $dryRun): int
    {
        $publicDisk = Storage::disk('public');
        $localDisk = Storage::disk('local');

        $files = array_values(array_filter(
            $publicDisk->allFiles('fixed-assets'),
            fn (string $path) => str_starts_with($path, 'fixed-assets/')
                && ! str_contains($path, '..')
                && ! str_contains($path, '\\')
                && ! str_contains($path, "\0"),
        ));
        sort($files);

        $batchId = now()->format('YmdHis').'-'.Str::lower(Str::random(8));
        $entries = [];
        $moved = 0;
        $deduped = 0;
        $conflicts = 0;
        $failures = 0;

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

                if (! $this->deleteAndVerifyAbsent($publicDisk, $path)) {
                    $this->error("DELETE_FAILED: Could not delete public:{$path} or file still exists.");
                    $entries[] = ['path' => $path, 'status' => 'delete_failed', 'sha256' => $sourceHash, 'backup_path' => $backupPath];
                    $failures++;

                    continue;
                }

                $entries[] = [
                    'path' => $path,
                    'status' => 'deduped',
                    'sha256' => $sourceHash,
                    'size' => $size,
                    'backup_path' => $backupPath,
                    'previously_existed_in_local' => true,
                ];
                $deduped++;

                continue;
            }

            if ($dryRun) {
                $this->line("[DRY-RUN] MOVE public:{$path} -> local:{$path}");
                $moved++;

                continue;
            }

            if (! $this->writeVerifiedCopy($publicDisk, $path, $backupPath === '' ? $localDisk : $localDisk, $backupPath, $sourceHash)) {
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

            if (! $this->deleteAndVerifyAbsent($publicDisk, $path)) {
                $this->error("DELETE_FAILED: Could not delete public:{$path} or file still exists.");
                $entries[] = ['path' => $path, 'status' => 'delete_failed', 'sha256' => $sourceHash, 'backup_path' => $backupPath];
                $failures++;

                continue;
            }

            $entries[] = [
                'path' => $path,
                'status' => 'moved',
                'sha256' => $sourceHash,
                'size' => $size,
                'backup_path' => $backupPath,
                'previously_existed_in_local' => false,
            ];
            $moved++;
        }

        if ($dryRun) {
            $this->info(sprintf('Dry-run complete: moved=%d deduped=%d conflicts=%d failures=%d', $moved, $deduped, $conflicts, $failures));

            return ($conflicts > 0 || $failures > 0) ? self::FAILURE : self::SUCCESS;
        }

        if ($conflicts === 0 && $failures === 0) {
            $this->pruneEmptyDirectories($publicDisk, 'fixed-assets');
        }

        $residual = $publicDisk->allFiles('fixed-assets');
        $complete = ($conflicts === 0 && $failures === 0 && count($residual) === 0);

        $manifest = [
            'batch_id' => $batchId,
            'status' => $complete ? 'completed' : 'incomplete',
            'migrated_at' => now()->toIso8601String(),
            'moved' => $moved,
            'deduped' => $deduped,
            'conflicts' => $conflicts,
            'failures' => $failures,
            'residual_public_files' => $residual,
            'entries' => $entries,
        ];

        $manifestPath = self::MANIFEST_DIR."/{$batchId}.json";
        if ($entries !== [] || ! $complete) {
            $localDisk->put($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }
        if ($entries !== []) {
            $localDisk->put(self::MANIFEST_DIR.'/latest.json', json_encode([
                'batch_id' => $batchId,
                'manifest_path' => $manifestPath,
                'status' => $manifest['status'],
                'updated_at' => now()->toIso8601String(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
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
     * previously private or newly created files. Verifies/restores migrated entries
     * inside private (local) storage using the manifest and SHA-256 verified backups.
     */
    private function handleSafeRollback(): int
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
            if (! in_array($status, ['moved', 'deduped'], true)) {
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

            if (! $this->writeVerifiedCopy($localDisk, $backupPath, $localDisk, $path, $expectedHash)) {
                $this->error("ROLLBACK_ERROR: Failed restoring {$path} into private storage.");
                $errors++;

                continue;
            }

            $restored++;
        }

        $residualPublic = $publicDisk->allFiles('fixed-assets');
        if ($residualPublic !== []) {
            $this->error('ROLLBACK_WARNING: Residual public Fixed Assets files detected; public exposure remains unsafe.');
            $errors++;
        }

        $manifest['rolled_back_at'] = now()->toIso8601String();
        $manifest['rollback_verified'] = $verified;
        $manifest['rollback_restored'] = $restored;
        $manifest['rollback_errors'] = $errors;
        $localDisk->put($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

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

        if (! $written || ! $targetDisk->exists($targetPath)) {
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
