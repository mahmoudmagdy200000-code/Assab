<?php

namespace Modules\FixedAssets\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class MigrateFixedAssetsPrivateStorageCommand extends Command
{
    protected $signature = 'fixed-assets:migrate-private-storage
        {--dry-run : Preview files without moving or deleting anything}
        {--rollback : Restore files from private (local) storage back to public storage}';

    protected $description = 'Idempotently migrate Fixed Assets files from public storage to private (local) storage without modifying non-Fixed-Assets files or DB records.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $rollback = (bool) $this->option('rollback');

        $sourceDiskName = $rollback ? 'local' : 'public';
        $targetDiskName = $rollback ? 'public' : 'local';

        $sourceDisk = Storage::disk($sourceDiskName);
        $targetDisk = Storage::disk($targetDiskName);

        $files = $sourceDisk->allFiles('fixed-assets');

        $moved = 0;
        $deduped = 0;
        $conflicts = 0;

        foreach ($files as $path) {
            if (! str_starts_with($path, 'fixed-assets/') || str_contains($path, '..')) {
                continue;
            }

            $sourceHash = $this->sha256($sourceDisk->readStream($path));
            if ($sourceHash === null) {
                $this->error("CONFLICT: Could not read {$sourceDiskName}:{$path}");
                $conflicts++;

                continue;
            }

            if ($targetDisk->exists($path)) {
                $targetHash = $this->sha256($targetDisk->readStream($path));
                if ($targetHash === $sourceHash) {
                    if ($dryRun) {
                        $this->line("[DRY-RUN] DEDUPE {$sourceDiskName}:{$path} (already verified in {$targetDiskName})");
                    } else {
                        $sourceDisk->delete($path);
                    }
                    $deduped++;

                    continue;
                }

                $this->error("CONFLICT: Hash mismatch for {$path} between {$sourceDiskName} and {$targetDiskName}; skipping.");
                $conflicts++;

                continue;
            }

            if ($dryRun) {
                $this->line("[DRY-RUN] MOVE {$sourceDiskName}:{$path} -> {$targetDiskName}:{$path}");
                $moved++;

                continue;
            }

            $stream = $sourceDisk->readStream($path);
            if (! is_resource($stream)) {
                $this->error("CONFLICT: Could not open stream for {$sourceDiskName}:{$path}");
                $conflicts++;

                continue;
            }

            $written = $targetDisk->writeStream($path, $stream);
            if (is_resource($stream)) {
                fclose($stream);
            }

            if (! $written || ! $targetDisk->exists($path)) {
                $this->error("CONFLICT: Failed writing {$targetDiskName}:{$path}");
                $conflicts++;

                continue;
            }

            $verifiedHash = $this->sha256($targetDisk->readStream($path));
            if ($verifiedHash !== $sourceHash) {
                $this->error("CONFLICT: Post-copy hash mismatch for {$path}; preserving source.");
                $conflicts++;

                continue;
            }

            $sourceDisk->delete($path);
            $moved++;
        }

        if (! $dryRun && $conflicts === 0 && ! $rollback) {
            $this->pruneEmptyDirectories($sourceDisk, 'fixed-assets');
        }

        $this->info(sprintf(
            '%s complete (%s -> %s): moved=%d deduped=%d conflicts=%d',
            $dryRun ? 'Dry-run' : ($rollback ? 'Rollback' : 'Migration'),
            $sourceDiskName,
            $targetDiskName,
            $moved,
            $deduped,
            $conflicts,
        ));

        return $conflicts > 0 ? self::FAILURE : self::SUCCESS;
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
