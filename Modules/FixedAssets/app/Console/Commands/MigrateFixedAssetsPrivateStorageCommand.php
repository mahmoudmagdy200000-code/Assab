<?php

namespace Modules\FixedAssets\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class MigrateFixedAssetsPrivateStorageCommand extends Command
{
    public const MANIFEST_DIR = 'fixed-assets-migration/manifests';

    public const JOURNAL_DIR = 'fixed-assets-migration/journals';

    public const BACKUP_DIR = 'fixed-assets-migration/backups';

    /** @var array<int, string> */
    private const MANAGED_ROOTS = [
        'fixed-assets',
        'brand-owner/asset-overview',
    ];

    protected $signature = 'fixed-assets:migrate-private-storage
        {--dry-run : Preview files without moving, backing up, restoring, or deleting anything}
        {--rollback : Verify/restore migrated entries in private storage from manifest/journal backup without reopening public access}
        {--manifest= : Specific manifest batch ID to use during --rollback}';

    protected $description = 'Idempotently migrate Fixed Assets & Asset Overview export files from public storage to private (local) storage with immutable verified journals, atomic manifest replacement, completion guarantees, and non-public rollback.';

    /** @var array<string, int> */
    private array $journalSeqByBatch = [];

    public function handle(): int
    {
        $this->journalSeqByBatch = [];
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

        $files = $this->scanAllManagedPublicFiles($publicDisk);

        $batchId = now()->format('YmdHis').'-'.Str::lower(Str::random(8));
        $manifestPath = self::MANIFEST_DIR."/{$batchId}.json";
        $entries = [];
        $moved = 0;
        $deduped = 0;
        $conflicts = 0;
        $failures = 0;

        if (! $dryRun && $files !== []) {
            if (! $this->appendVerifiedJournal($localDisk, $batchId, 'init', ['batch_id' => $batchId, 'total_files' => count($files)])) {
                $this->error('JOURNAL_FAILED: Could not persist initial immutable migration journal.');

                return self::FAILURE;
            }

            $initialManifest = $this->buildManifest($batchId, 'in_progress', $moved, $deduped, $conflicts, $failures, [], $entries);
            if (! $this->persistManifestAndLatest($localDisk, $manifestPath, $batchId, $initialManifest)) {
                $this->error('MANIFEST_FAILED: Could not persist/verify initial migration manifest before modifying public storage.');

                return self::FAILURE;
            }
        }

        foreach ($files as $path) {
            if (! $this->isSafeManagedPath($path)) {
                $this->error("UNSAFE_SKIPPED_PATH: Managed public file has unsafe path {$path}; refusing to complete.");
                $entries[] = ['path' => $path, 'status' => 'skipped_unsafe'];
                $failures++;
                if (! $dryRun) {
                    $this->appendVerifiedJournal($localDisk, $batchId, 'skipped_unsafe', ['path' => $path]);
                }

                continue;
            }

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
                        $this->appendVerifiedJournal($localDisk, $batchId, 'conflict', ['path' => $path, 'public_sha256' => $sourceHash, 'local_sha256' => $localHash]);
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

                $entry = [
                    'path' => $path,
                    'status' => 'copied_pending_delete',
                    'sha256' => $sourceHash,
                    'size' => $size,
                    'backup_path' => $backupPath,
                    'previously_existed_in_local' => true,
                ];
                $entryIndex = count($entries);
                $entries[] = $entry;

                if (! $this->appendVerifiedJournal($localDisk, $batchId, 'copied_pending_delete', $entry)) {
                    $this->error("JOURNAL_FAILED: Could not record immutable journal before deleting public:{$path}; preserving public original.");

                    return self::FAILURE;
                }

                $preDeleteManifest = $this->buildManifest($batchId, 'in_progress', $moved, $deduped, $conflicts, $failures, [], $entries);
                if (! $this->persistManifestAndLatest($localDisk, $manifestPath, $batchId, $preDeleteManifest)) {
                    $this->error("MANIFEST_FAILED: Could not persist/verify manifest before deleting public:{$path}; aborting without deleting original.");

                    return self::FAILURE;
                }

                if (! $this->deleteAndVerifyAbsent($publicDisk, $path)) {
                    $this->error("DELETE_FAILED: Could not delete public:{$path} or file still exists.");
                    $entries[$entryIndex]['status'] = 'delete_failed';
                    $failures++;
                    $this->appendVerifiedJournal($localDisk, $batchId, 'delete_failed', $entries[$entryIndex]);
                    $this->persistManifestAndLatest($localDisk, $manifestPath, $batchId, $this->buildManifest($batchId, 'in_progress', $moved, $deduped, $conflicts, $failures, [], $entries));

                    continue;
                }

                $entries[$entryIndex]['status'] = 'deduped';
                $deduped++;
                if (! $this->appendVerifiedJournal($localDisk, $batchId, 'deduped', $entries[$entryIndex])) {
                    $this->error("JOURNAL_FAILED: Could not record post-delete dedupe journal for {$path}.");

                    return self::FAILURE;
                }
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

            $entry = [
                'path' => $path,
                'status' => 'copied_pending_delete',
                'sha256' => $sourceHash,
                'size' => $size,
                'backup_path' => $backupPath,
                'previously_existed_in_local' => false,
            ];
            $entryIndex = count($entries);
            $entries[] = $entry;

            if (! $this->appendVerifiedJournal($localDisk, $batchId, 'copied_pending_delete', $entry)) {
                $this->error("JOURNAL_FAILED: Could not record immutable journal before deleting public:{$path}; preserving public original.");

                return self::FAILURE;
            }

            // Persist & verify durable manifest + latest.json atomically BEFORE deleting public original.
            $preDeleteManifest = $this->buildManifest($batchId, 'in_progress', $moved, $deduped, $conflicts, $failures, [], $entries);
            if (! $this->persistManifestAndLatest($localDisk, $manifestPath, $batchId, $preDeleteManifest)) {
                $this->error("MANIFEST_FAILED: Could not persist/verify manifest before deleting public:{$path}; preserving public original.");

                return self::FAILURE;
            }

            if (! $this->deleteAndVerifyAbsent($publicDisk, $path)) {
                $this->error("DELETE_FAILED: Could not delete public:{$path} or file still exists.");
                $entries[$entryIndex]['status'] = 'delete_failed';
                $failures++;
                $this->appendVerifiedJournal($localDisk, $batchId, 'delete_failed', $entries[$entryIndex]);
                $this->persistManifestAndLatest($localDisk, $manifestPath, $batchId, $this->buildManifest($batchId, 'in_progress', $moved, $deduped, $conflicts, $failures, [], $entries));

                continue;
            }

            $entries[$entryIndex]['status'] = 'moved';
            $moved++;
            if (! $this->appendVerifiedJournal($localDisk, $batchId, 'moved', $entries[$entryIndex])) {
                $this->error("JOURNAL_FAILED: Could not record post-delete move journal for {$path}.");

                return self::FAILURE;
            }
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

        $residual = $this->scanAllManagedPublicFiles($publicDisk);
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
            $this->appendVerifiedJournal($localDisk, $batchId, $complete ? 'completed' : 'incomplete', ['residual_count' => count($residual)]);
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
     * previously private, newer, or unrelated files. Validates the full recovery plan
     * (all accounted batches, journal integrity, manifest/journal parity, destination
     * safety, backup SHA-256, and residual public scan) BEFORE performing any mutation.
     */
    private function handleSafeRollback(bool $dryRun): int
    {
        $localDisk = Storage::disk('local');
        $publicDisk = Storage::disk('public');

        $manifestOption = $this->option('manifest');
        $plan = $this->resolveRecoveryPlan($localDisk, $manifestOption);
        if ($plan['batches'] === [] && $plan['corrupted_batches'] === 0 && $plan['corrupted_journal_entries'] === 0) {
            $this->error('ROLLBACK_ABORTED: No valid private migration manifest or verified journal found.');

            return self::FAILURE;
        }

        $verified = 0;
        $toRestore = [];
        $errors = $plan['corrupted_batches'] + $plan['corrupted_journal_entries'];
        $accountedBatches = count($plan['batches']);

        foreach ($plan['corrupted_messages'] as $msg) {
            $this->error($msg);
        }

        foreach ($plan['entries'] as $entry) {
            $status = $entry['status'] ?? '';
            if (! in_array($status, ['moved', 'deduped', 'copied_pending_delete', 'delete_failed'], true)) {
                continue;
            }

            $path = (string) ($entry['path'] ?? '');
            $expectedHash = (string) ($entry['sha256'] ?? '');
            $backupPath = (string) ($entry['backup_path'] ?? '');

            if ($path === '' || $expectedHash === '') {
                $this->error("ROLLBACK_ERROR: Incomplete recovery entry metadata for path '{$path}'.");
                $errors++;

                continue;
            }

            if ($localDisk->exists($path)) {
                $actualHash = $this->sha256($localDisk->readStream($path));
                if ($actualHash === $expectedHash) {
                    $verified++;

                    continue;
                }

                $this->error("ROLLBACK_CONFLICT: Destination private file exists with different content at {$path}; preserving existing private file.");
                $errors++;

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

            $toRestore[] = [
                'path' => $path,
                'backup_path' => $backupPath,
                'sha256' => $expectedHash,
            ];
        }

        $residualPublic = $this->scanAllManagedPublicFiles($publicDisk);
        if ($residualPublic !== []) {
            $this->error('ROLLBACK_WARNING: Residual public managed files detected; public exposure remains unsafe.');
            $errors++;
        }

        if ($errors > 0) {
            if ($dryRun) {
                $this->info(sprintf(
                    'Dry-run safe rollback: batches=%d verified=%d would_restore=%d errors=%d residual_public=%d',
                    $accountedBatches,
                    $verified,
                    count($toRestore),
                    $errors,
                    count($residualPublic),
                ));
            } else {
                $this->error(sprintf(
                    'ROLLBACK_ABORTED: Recovery validation failed (errors=%d); no destination files or recovery records were modified.',
                    $errors,
                ));
            }

            return self::FAILURE;
        }

        if ($dryRun) {
            foreach ($toRestore as $item) {
                $this->line("[DRY-RUN] RESTORE local:{$item['backup_path']} -> local:{$item['path']}");
            }
            $this->info(sprintf(
                'Dry-run safe rollback: batches=%d verified=%d would_restore=%d errors=0 residual_public=0',
                $accountedBatches,
                $verified,
                count($toRestore),
            ));

            return self::SUCCESS;
        }

        $restored = 0;
        foreach ($toRestore as $item) {
            $path = $item['path'];
            $backupPath = $item['backup_path'];
            $expectedHash = $item['sha256'];

            if ($localDisk->exists($path)) {
                $this->error("ROLLBACK_CONFLICT: Destination private file appeared at {$path}; preserving existing private file.");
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

        if ($errors > 0) {
            $this->error(sprintf(
                'ROLLBACK_ABORTED: Recovery copy failed (errors=%d, restored=%d); skipping rollback audit record.',
                $errors,
                $restored,
            ));

            return self::FAILURE;
        }

        foreach ($plan['batches'] as $batchRecord) {
            $batchId = (string) ($batchRecord['batch_id'] ?? '');
            $manifestPath = $batchRecord['manifest_path'];
            $manifest = $batchRecord['manifest'];

            $manifest['rolled_back_at'] = now()->toIso8601String();
            $manifest['rollback_verified'] = $verified;
            $manifest['rollback_restored'] = $restored;
            $manifest['rollback_errors'] = 0;

            if ($batchId !== '' && ! $this->appendVerifiedJournal($localDisk, $batchId, 'rolled_back', [
                'verified' => $verified,
                'restored' => $restored,
                'errors' => 0,
            ])) {
                $this->error("JOURNAL_FAILED: Could not persist rollback journal entry for batch {$batchId}.");

                return self::FAILURE;
            }

            if ($manifestPath !== null && ($manifest['status'] ?? '') !== 'reconstructed_from_journal' && ! $this->writeAtomicVerifiedJson($localDisk, $manifestPath, $manifest)) {
                $this->error("MANIFEST_FAILED: Could not persist rollback audit state for batch {$batchId}.");

                return self::FAILURE;
            }
        }

        $this->info(sprintf(
            'Safe private rollback complete (public access kept closed): batches=%d verified=%d restored=%d residual_public=0',
            $accountedBatches,
            $verified,
            $restored,
        ));

        return self::SUCCESS;
    }

    /**
     * Resolve recovery plan resiliently:
     * - When --manifest is given, resolve only that specific batch (manifest JSON -> journal fallback).
     * - When --manifest is omitted, account for EVERY batch across manifests, journals, and latest.json,
     *   ordered chronologically so newer valid entries for the same path supersede older ones, while
     *   earlier-batch entries remain covered and any corrupted recovery record is surfaced.
     *
     * @return array{
     *     batches: array<int, array{batch_id: string, manifest_path: ?string, manifest: array<string, mixed>}>,
     *     entries: array<int, array<string, mixed>>,
     *     corrupted_batches: int,
     *     corrupted_journal_entries: int,
     *     corrupted_messages: array<int, string>
     * }
     */
    private function resolveRecoveryPlan($localDisk, mixed $manifestOption): array
    {
        $batches = [];
        $entriesByPath = [];
        $corruptedBatches = 0;
        $corruptedJournalEntries = 0;
        $corruptedMessages = [];

        if (is_string($manifestOption) && $manifestOption !== '') {
            $batchId = str_ends_with($manifestOption, '.json')
                ? pathinfo($manifestOption, PATHINFO_FILENAME)
                : $manifestOption;
            $manifestPath = str_ends_with($manifestOption, '.json')
                ? $manifestOption
                : self::MANIFEST_DIR."/{$batchId}.json";

            $resolved = $this->resolveSingleBatch($localDisk, $batchId, $manifestPath);
            $corruptedJournalEntries += $resolved['corrupted_journal_entries'];
            array_push($corruptedMessages, ...$resolved['corrupted_messages']);

            if ($resolved['manifest'] === null) {
                if ($resolved['corrupted_journal_entries'] > 0 || $localDisk->exists($manifestPath) || $localDisk->exists(self::JOURNAL_DIR."/{$batchId}")) {
                    $corruptedBatches++;
                    $corruptedMessages[] = "ROLLBACK_ERROR: Corrupted or unrecoverable recovery record for batch {$batchId}.";
                }

                return [
                    'batches' => [],
                    'entries' => [],
                    'corrupted_batches' => $corruptedBatches,
                    'corrupted_journal_entries' => $corruptedJournalEntries,
                    'corrupted_messages' => $corruptedMessages,
                ];
            }

            foreach ($resolved['manifest']['entries'] as $entry) {
                if (is_array($entry) && is_string($entry['path'] ?? null)) {
                    $entriesByPath[$entry['path']] = $entry;
                }
            }

            return [
                'batches' => [[
                    'batch_id' => $batchId,
                    'manifest_path' => $manifestPath,
                    'manifest' => $resolved['manifest'],
                ]],
                'entries' => array_values($entriesByPath),
                'corrupted_batches' => $corruptedBatches,
                'corrupted_journal_entries' => $corruptedJournalEntries,
                'corrupted_messages' => $corruptedMessages,
            ];
        }

        // Discover EVERY batch across journals, manifests, and latest.json.
        $discovered = [];

        foreach ($localDisk->directories(self::JOURNAL_DIR) as $dir) {
            $batchId = basename($dir);
            if ($batchId !== '') {
                $discovered[$batchId] = self::MANIFEST_DIR."/{$batchId}.json";
            }
        }

        foreach ($localDisk->files(self::MANIFEST_DIR) as $manifestFile) {
            $base = basename($manifestFile);
            if (! str_ends_with($manifestFile, '.json') || $base === 'latest.json' || str_contains($manifestFile, '.tmp.')) {
                continue;
            }
            $batchId = pathinfo($manifestFile, PATHINFO_FILENAME);
            if ($batchId !== '') {
                $discovered[$batchId] = $manifestFile;
            }
        }

        $latestBatchId = null;
        $latest = $this->readValidJson($localDisk, self::MANIFEST_DIR.'/latest.json');
        if (is_array($latest) && is_string($latest['manifest_path'] ?? null)) {
            $latestManifestPath = $latest['manifest_path'];
            $latestBatchId = is_string($latest['batch_id'] ?? null) && $latest['batch_id'] !== ''
                ? $latest['batch_id']
                : pathinfo($latestManifestPath, PATHINFO_FILENAME);
            if ($latestBatchId !== '') {
                $discovered[$latestBatchId] = $latestManifestPath;
            }
        }

        if ($discovered === []) {
            return [
                'batches' => [],
                'entries' => [],
                'corrupted_batches' => 0,
                'corrupted_journal_entries' => 0,
                'corrupted_messages' => [],
            ];
        }

        // Order batches chronologically (timestamp/migrated_at, with latest.json batch last if same second).
        $batchList = [];
        foreach ($discovered as $batchId => $manifestPath) {
            $resolved = $this->resolveSingleBatch($localDisk, $batchId, $manifestPath);
            $sortKey = $this->batchSortTimestamp($localDisk, $batchId, $resolved['manifest']);
            $isLatest = ($latestBatchId !== null && $batchId === $latestBatchId) ? 1 : 0;
            $batchList[] = [
                'batch_id' => $batchId,
                'manifest_path' => $manifestPath,
                'resolved' => $resolved,
                'sort_ts' => $sortKey,
                'is_latest' => $isLatest,
            ];
        }

        usort($batchList, static function (array $a, array $b): int {
            return [$a['sort_ts'], $a['is_latest'], $a['batch_id']]
                <=> [$b['sort_ts'], $b['is_latest'], $b['batch_id']];
        });

        foreach ($batchList as $item) {
            $batchId = $item['batch_id'];
            $manifestPath = $item['manifest_path'];
            $resolved = $item['resolved'];

            $corruptedJournalEntries += $resolved['corrupted_journal_entries'];
            array_push($corruptedMessages, ...$resolved['corrupted_messages']);

            if ($resolved['manifest'] === null) {
                if ($resolved['empty_clean_journal']) {
                    continue;
                }
                $corruptedBatches++;
                $corruptedMessages[] = "ROLLBACK_ERROR: Corrupted or unrecoverable recovery record for batch {$batchId}.";

                continue;
            }

            $batches[] = [
                'batch_id' => $batchId,
                'manifest_path' => $manifestPath,
                'manifest' => $resolved['manifest'],
            ];

            foreach ($resolved['manifest']['entries'] as $entry) {
                if (is_array($entry) && is_string($entry['path'] ?? null)) {
                    $entriesByPath[$entry['path']] = $entry;
                }
            }
        }

        return [
            'batches' => $batches,
            'entries' => array_values($entriesByPath),
            'corrupted_batches' => $corruptedBatches,
            'corrupted_journal_entries' => $corruptedJournalEntries,
            'corrupted_messages' => $corruptedMessages,
        ];
    }

    /**
     * @return array{
     *     manifest: ?array<string, mixed>,
     *     corrupted_journal_entries: int,
     *     corrupted_messages: array<int, string>,
     *     empty_clean_journal: bool
     * }
     */
    private function resolveSingleBatch($localDisk, string $batchId, string $manifestPath): array
    {
        $manifest = $this->readValidManifest($localDisk, $manifestPath);
        $hasJournalDir = $localDisk->exists(self::JOURNAL_DIR."/{$batchId}");

        if (! $hasJournalDir) {
            return [
                'manifest' => $manifest,
                'corrupted_journal_entries' => 0,
                'corrupted_messages' => [],
                'empty_clean_journal' => false,
            ];
        }

        $journal = $this->reconstructManifestFromJournal($localDisk, $batchId);
        $corruptedEntries = $journal['corrupted_entries'];
        $corruptedMessages = $journal['corrupted_messages'];

        if ($manifest !== null) {
            if ($corruptedEntries === 0 && $journal['has_forward_events']) {
                $mismatchMessages = $this->verifyManifestMatchesJournal($batchId, $manifest, $journal['manifest'] ?? ['entries' => []]);
                if ($mismatchMessages !== []) {
                    $corruptedEntries += count($mismatchMessages);
                    array_push($corruptedMessages, ...$mismatchMessages);
                }
            }

            return [
                'manifest' => $manifest,
                'corrupted_journal_entries' => $corruptedEntries,
                'corrupted_messages' => $corruptedMessages,
                'empty_clean_journal' => false,
            ];
        }

        return [
            'manifest' => $journal['manifest'],
            'corrupted_journal_entries' => $corruptedEntries,
            'corrupted_messages' => $corruptedMessages,
            'empty_clean_journal' => ($journal['manifest'] === null && $journal['valid_events'] > 0 && $corruptedEntries === 0),
        ];
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  array<string, mixed>  $journalManifest
     * @return array<int, string>
     */
    private function verifyManifestMatchesJournal(string $batchId, array $manifest, array $journalManifest): array
    {
        $trackedStatuses = ['moved', 'deduped', 'copied_pending_delete', 'delete_failed', 'conflict'];
        $manifestByPath = [];
        foreach ($manifest['entries'] ?? [] as $entry) {
            if (! is_array($entry) || ! is_string($entry['path'] ?? null)) {
                continue;
            }
            if (! in_array((string) ($entry['status'] ?? ''), $trackedStatuses, true)) {
                continue;
            }
            $manifestByPath[$entry['path']] = $entry;
        }

        $journalByPath = [];
        foreach ($journalManifest['entries'] ?? [] as $entry) {
            if (! is_array($entry) || ! is_string($entry['path'] ?? null)) {
                continue;
            }
            if (! in_array((string) ($entry['status'] ?? ''), $trackedStatuses, true)) {
                continue;
            }
            $journalByPath[$entry['path']] = $entry;
        }

        $messages = [];
        foreach ($journalByPath as $path => $jEntry) {
            if (! isset($manifestByPath[$path])) {
                $messages[] = "ROLLBACK_ERROR: Manifest/journal mismatch in batch {$batchId}; missing manifest entry for {$path}.";

                continue;
            }
            $mHash = (string) ($manifestByPath[$path]['sha256'] ?? $manifestByPath[$path]['public_sha256'] ?? '');
            $jHash = (string) ($jEntry['sha256'] ?? $jEntry['public_sha256'] ?? '');
            if ($mHash !== $jHash) {
                $messages[] = "ROLLBACK_ERROR: Manifest/journal sha256 mismatch in batch {$batchId} for {$path}.";
            }

            $mStatus = (string) ($manifestByPath[$path]['status'] ?? '');
            $jStatus = (string) ($jEntry['status'] ?? '');
            if ($mStatus !== $jStatus) {
                $messages[] = "ROLLBACK_ERROR: Manifest/journal status mismatch in batch {$batchId} for {$path}.";
            }

            $mBackup = (string) ($manifestByPath[$path]['backup_path'] ?? '');
            $jBackup = (string) ($jEntry['backup_path'] ?? '');
            if ($mBackup !== $jBackup) {
                $messages[] = "ROLLBACK_ERROR: Manifest/journal backup_path mismatch in batch {$batchId} for {$path}.";
            }
        }

        foreach ($manifestByPath as $path => $mEntry) {
            if (! isset($journalByPath[$path])) {
                $messages[] = "ROLLBACK_ERROR: Manifest/journal mismatch in batch {$batchId}; unjournaled manifest entry for {$path}.";
            }
        }

        return $messages;
    }

    private function batchSortTimestamp($localDisk, string $batchId, ?array $manifest): int
    {
        if (is_array($manifest) && is_string($manifest['migrated_at'] ?? null)) {
            $ts = strtotime($manifest['migrated_at']);
            if ($ts !== false) {
                return $ts;
            }
        }

        if (preg_match('/^(\d{4})(\d{2})(\d{2})(\d{2})(\d{2})(\d{2})/', $batchId, $m) === 1) {
            $ts = strtotime("{$m[1]}-{$m[2]}-{$m[3]} {$m[4]}:{$m[5]}:{$m[6]}");
            if ($ts !== false) {
                return $ts;
            }
        }

        $dir = self::JOURNAL_DIR."/{$batchId}";
        if ($localDisk->exists($dir)) {
            $files = $localDisk->files($dir);
            if ($files !== []) {
                return (int) $localDisk->lastModified($files[0]);
            }
        }

        return 0;
    }

    private function readValidManifest($disk, string $path): ?array
    {
        $decoded = $this->readValidJson($disk, $path);
        if (! is_array($decoded) || ! isset($decoded['entries']) || ! is_array($decoded['entries'])) {
            return null;
        }

        return $decoded;
    }

    private function readValidJson($disk, string $path): ?array
    {
        if (! $disk->exists($path)) {
            return null;
        }
        $raw = $disk->get($path);
        if (! is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return array{
     *     manifest: ?array<string, mixed>,
     *     valid_events: int,
     *     has_forward_events: bool,
     *     corrupted_entries: int,
     *     corrupted_messages: array<int, string>
     * }
     */
    private function reconstructManifestFromJournal($localDisk, string $batchId): array
    {
        $dir = self::JOURNAL_DIR."/{$batchId}";
        if (! $localDisk->exists($dir)) {
            return [
                'manifest' => null,
                'valid_events' => 0,
                'has_forward_events' => false,
                'corrupted_entries' => 0,
                'corrupted_messages' => [],
            ];
        }

        $files = array_values(array_filter(
            $localDisk->files($dir),
            fn (string $f) => str_ends_with($f, '.json') && ! str_contains($f, '.tmp.'),
        ));
        sort($files);

        $entriesByPath = [];
        $validEvents = 0;
        $hasForwardEvents = false;
        $corruptedEntries = 0;
        $corruptedMessages = [];

        foreach ($files as $file) {
            $record = $this->readValidJson($localDisk, $file);
            if (! is_array($record)) {
                $corruptedEntries++;
                $corruptedMessages[] = "ROLLBACK_ERROR: Corrupted journal JSON at {$file}.";

                continue;
            }
            $expectedHash = (string) ($record['entry_sha256'] ?? '');
            $payload = $record['payload'] ?? null;
            $event = (string) ($record['event'] ?? '');
            if ($expectedHash === '' || ! is_array($payload) || $event === '') {
                $corruptedEntries++;
                $corruptedMessages[] = "ROLLBACK_ERROR: Incomplete journal metadata at {$file}.";

                continue;
            }

            $canonical = json_encode(['batch_id' => $record['batch_id'] ?? '', 'seq' => $record['seq'] ?? 0, 'event' => $event, 'payload' => $payload], JSON_UNESCAPED_SLASHES);
            if (! is_string($canonical) || hash('sha256', $canonical) !== $expectedHash) {
                $corruptedEntries++;
                $corruptedMessages[] = "ROLLBACK_ERROR: Journal entry_sha256 mismatch at {$file}.";

                continue;
            }

            $validEvents++;
            if ($event !== 'rolled_back') {
                $hasForwardEvents = true;
            }
            if (in_array($event, ['copied_pending_delete', 'moved', 'deduped', 'delete_failed', 'conflict'], true) && is_string($payload['path'] ?? null)) {
                $entriesByPath[$payload['path']] = $payload;
            }
        }

        if ($validEvents === 0 || $entriesByPath === []) {
            return [
                'manifest' => null,
                'valid_events' => $validEvents,
                'has_forward_events' => $hasForwardEvents,
                'corrupted_entries' => $corruptedEntries,
                'corrupted_messages' => $corruptedMessages,
            ];
        }

        return [
            'manifest' => [
                'batch_id' => $batchId,
                'status' => 'reconstructed_from_journal',
                'entries' => array_values($entriesByPath),
            ],
            'valid_events' => $validEvents,
            'has_forward_events' => $hasForwardEvents,
            'corrupted_entries' => $corruptedEntries,
            'corrupted_messages' => $corruptedMessages,
        ];
    }

    /**
     * Scan ALL files under managed public roots, including skipped or malformed names,
     * so completion verification never silently ignores residual public files.
     *
     * @return array<int, string>
     */
    private function scanAllManagedPublicFiles($publicDisk): array
    {
        $collected = [];
        foreach (self::MANAGED_ROOTS as $root) {
            foreach ($publicDisk->allFiles($root) as $path) {
                $collected[] = $path;
            }
        }
        $collected = array_values(array_unique($collected));
        sort($collected);

        return $collected;
    }

    private function isSafeManagedPath(string $path): bool
    {
        if (str_contains($path, '..') || str_contains($path, '\\') || str_contains($path, "\0")) {
            return false;
        }

        foreach (self::MANAGED_ROOTS as $root) {
            if (str_starts_with($path, $root.'/')) {
                return true;
            }
        }

        return false;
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

    private function appendVerifiedJournal($localDisk, string $batchId, string $event, array $payload): bool
    {
        if (! isset($this->journalSeqByBatch[$batchId])) {
            $dir = self::JOURNAL_DIR."/{$batchId}";
            $maxSeq = 0;
            if ($localDisk->exists($dir)) {
                foreach ($localDisk->files($dir) as $existingFile) {
                    if (preg_match('/^(\d+)-/', basename($existingFile), $m) === 1) {
                        $maxSeq = max($maxSeq, (int) $m[1]);
                    }
                }
            }
            $this->journalSeqByBatch[$batchId] = $maxSeq;
        }

        $this->journalSeqByBatch[$batchId]++;
        $seq = $this->journalSeqByBatch[$batchId];
        $paddedSeq = str_pad((string) $seq, 5, '0', STR_PAD_LEFT);
        $journalPath = self::JOURNAL_DIR."/{$batchId}/{$paddedSeq}-{$event}.json";

        $canonical = json_encode([
            'batch_id' => $batchId,
            'seq' => $seq,
            'event' => $event,
            'payload' => $payload,
        ], JSON_UNESCAPED_SLASHES);
        if (! is_string($canonical)) {
            return false;
        }

        $record = [
            'batch_id' => $batchId,
            'seq' => $seq,
            'event' => $event,
            'recorded_at' => now()->toIso8601String(),
            'entry_sha256' => hash('sha256', $canonical),
            'payload' => $payload,
        ];

        return $this->writeAtomicVerifiedJson($localDisk, $journalPath, $record);
    }

    private function persistManifestAndLatest($localDisk, string $manifestPath, string $batchId, array $manifest): bool
    {
        if (! $this->writeAtomicVerifiedJson($localDisk, $manifestPath, $manifest)) {
            return false;
        }

        return $this->writeAtomicVerifiedJson($localDisk, self::MANIFEST_DIR.'/latest.json', [
            'batch_id' => $batchId,
            'manifest_path' => $manifestPath,
            'status' => $manifest['status'],
            'updated_at' => now()->toIso8601String(),
        ]);
    }

    private function writeAtomicVerifiedJson($disk, string $path, array $payload): bool
    {
        $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (! is_string($encoded) || $encoded === '') {
            return false;
        }

        $expectedHash = hash('sha256', $encoded);
        $tmpPath = $path.'.tmp.'.Str::lower(Str::random(8));

        try {
            $written = $disk->put($tmpPath, $encoded);
            if ($written !== true || ! $disk->exists($tmpPath)) {
                return false;
            }

            $readBack = $disk->get($tmpPath);
            if (! is_string($readBack) || hash('sha256', $readBack) !== $expectedHash || ! is_array(json_decode($readBack, true))) {
                $disk->delete($tmpPath);

                return false;
            }

            if ($disk->move($tmpPath, $path) !== true || ! $disk->exists($path)) {
                $disk->delete($tmpPath);

                return false;
            }

            $finalReadBack = $disk->get($path);

            return is_string($finalReadBack) && hash('sha256', $finalReadBack) === $expectedHash;
        } catch (Throwable) {
            try {
                $disk->delete($tmpPath);
            } catch (Throwable) {
                // Ignore cleanup failure
            }

            return false;
        }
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
