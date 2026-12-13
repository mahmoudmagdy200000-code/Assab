<?php

namespace Modules\BrandOwner\Console\Commands;

use Illuminate\Console\Command;
use Modules\BrandOwner\Services\BrandOwnerReportExportStorageMigration;

class PrivatizeBrandOwnerReportExportsCommand extends Command
{
    protected $signature = 'brand-owner:privatize-report-exports {--commit : Copy, hash-verify, then remove managed public report files}';

    protected $description = 'Preview or privatize known legacy Brand Owner report export files; preview is the default.';

    public function handle(BrandOwnerReportExportStorageMigration $migration): int
    {
        $commit = (bool) $this->option('commit');
        $rows = $migration->run($commit);

        $this->table(
            ['Export ID', 'Owner ID', 'Path', 'Scope metadata', 'Status', 'Source SHA-256'],
            array_map(fn (array $row) => [
                $row['export_id'] ?? '',
                $row['owner_id'] ?? '',
                $row['path'] ?? '',
                ($row['tenant_scope_verified'] ?? false) ? 'verified' : 'unverified; deny download',
                $row['status'],
                $row['source_sha256'] ?? '',
            ], $rows),
        );

        $this->line($commit
            ? 'COMMIT mode: each source was removed only after a private copy passed SHA-256 verification.'
            : 'DRY RUN: no files were changed. Review every row before a separately authorized --commit.');
        $this->warn('Rows without recorded authorization scope remain inaccessible through the application after migration.');

        foreach ($rows as $row) {
            if (in_array($row['status'], ['source_read_failed', 'private_write_failed', 'private_verify_failed', 'hash_conflict', 'public_delete_failed'], true)) {
                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }
}
