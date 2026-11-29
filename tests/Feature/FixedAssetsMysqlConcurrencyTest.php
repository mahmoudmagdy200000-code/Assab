<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\Asset;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\FixedAssets\Models\FixedAsset;
use Modules\FixedAssets\Services\TransferDisposalService;
use Tests\TestCase;

class FixedAssetsMysqlConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (Artisan::call('migrate:fresh', ['--force' => true]) !== 0) {
            throw new \RuntimeException('Could not initialize the disposable MySQL 8.4 concurrency schema.');
        }
    }

    public function test_mysql_serializes_concurrent_transfer_creation_and_custody_replay_on_two_connections(): void
    {
        $this->assertSame('mysql', DB::connection()->getDriverName(), 'This test is an InnoDB verification, not a SQLite substitute.');

        $company = AsabCompany::create(['name' => 'FA R2 concurrent', 'plan' => 'Basic', 'status' => 'active']);
        $brand = AsabBrand::create(['company_id' => $company->id, 'name' => 'FA R2 concurrent', 'status' => 'active']);
        $source = Branch::factory()->create(['asab_company_id' => $company->id, 'asab_brand_id' => $brand->id]);
        $destination = Branch::factory()->create(['asab_company_id' => $company->id, 'asab_brand_id' => $brand->id]);
        $manager = BranchManager::factory()->create(['branch_id' => $source->id]);
        $asset = FixedAsset::create([
            'asab_asset_id' => (string) Str::uuid(), 'name' => 'Concurrent transfer asset',
            'code' => 'FA-MYSQL-R2-'.Str::upper(Str::random(6)), 'branch_id' => $source->id,
            'status' => 'excellent', 'value' => '25.00',
        ]);
        app(TransferDisposalService::class)->create([
            'type' => 'transfer_to_branch', 'branchId' => $destination->id,
            'assets' => [['assetId' => $asset->id, 'transferReason' => 'Original active request']],
        ], $manager);

        $this->assertConcurrentWorkerBlocksAndReturns(
            ['transfer', $manager->id, $asset->id, $destination->id],
            'transfer_conflict',
            fn () => DB::table('fixed_assets')->where('id', $asset->id)->lockForUpdate()->first(),
        );

        $dashboardAsset = Asset::create([
            'company_id' => $company->id, 'public_id' => 'FA-CR2-'.Str::upper(Str::random(6)),
            'name' => 'Concurrent custody asset', 'category' => 'equipment', 'branch_id' => $source->id,
            'cost' => 2500, 'status' => 'confirmed', 'custodian' => 'Original custodian',
        ]);
        $requestKey = (string) Str::uuid();
        $this->assertConcurrentWorkerBlocksAndReturns(
            ['custody', $company->id, $dashboardAsset->id, $source->id, $manager->id, $requestKey],
            'duplicate_custody_key',
            function () use ($company, $dashboardAsset, $source, $manager, $requestKey) {
                DB::table('asab_asset_custody_transfers')->insert([
                    'id' => (string) Str::uuid(), 'company_id' => $company->id, 'asset_id' => $dashboardAsset->id,
                    'from_branch_id' => $source->id, 'to_branch_id' => $source->id,
                    'from_name' => 'Original custodian', 'to_name' => 'First custodian',
                    'reason' => 'Concurrent idempotency regression', 'actor_id' => $manager->id,
                    'actor_type' => 'branch_manager', 'actor_name' => 'Test actor', 'request_key' => $requestKey,
                    'transferred_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            },
        );
    }

    /** @param list<string> $arguments */
    private function assertConcurrentWorkerBlocksAndReturns(array $arguments, string $expectedResult, callable $lockAndSeed): void
    {
        DB::beginTransaction();
        $process = null;
        $pipes = [];

        try {
            $lockAndSeed();
            $process = proc_open(
                [PHP_BINARY, base_path('tests/Support/fixed_assets_mysql_concurrency_worker.php'), ...$arguments],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                base_path(),
            );
            $this->assertIsResource($process, 'The second MySQL client process must start.');
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 10);
            $connectionLine = fgets($pipes[1]);
            $this->assertMatchesRegularExpression('/^CONNECTION_ID=\d+/', (string) $connectionLine);
            $connectionId = (int) substr(trim((string) $connectionLine), strlen('CONNECTION_ID='));

            $lockWaitObserved = false;
            for ($attempt = 0; $attempt < 100; $attempt++) {
                $lockWaitObserved = (int) DB::table('performance_schema.data_lock_waits as w')
                    ->join('performance_schema.threads as t', 't.thread_id', '=', 'w.requesting_thread_id')
                    ->where('t.processlist_id', $connectionId)
                    ->count() > 0;
                if ($lockWaitObserved) {
                    break;
                }
                usleep(50000);
            }
            $this->assertTrue($lockWaitObserved, 'MySQL must report the second independent connection waiting on the held row/unique-key lock.');

            DB::commit();
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);
            $process = null;

            $this->assertSame(0, $exitCode, (string) $stderr);
            $this->assertStringContainsString('RESULT='.$expectedResult, (string) $stdout);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            if (is_resource($process)) {
                proc_terminate($process);
                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) fclose($pipe);
                }
                proc_close($process);
            }
        }
    }
}
