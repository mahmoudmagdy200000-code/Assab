<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use Illuminate\Support\Str;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\ErpBatch;
use Modules\Admin\Models\Operation;
use Modules\Admin\Services\ErpBatchService;
use Modules\Branch\Models\Branch;
use Tests\TestCase;

/**
 * R17: exercise the real authenticated retry endpoint with two independent
 * MySQL connections and different roles/idempotency keys. Connector calls are
 * replaced by a local synthetic probe; no ERP endpoint is configured.
 */
final class ErpBatchRetryMySqlRaceTest extends TestCase
{
    private array $workers = [];
    private array $workerExitCodes = [];
    private ?string $companyId = null;
    private ?string $operationId = null;
    private ?string $batchId = null;
    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertIsolatedMySql();
        $this->createFailedBatch();
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            if (is_resource($worker['process'])) {
                if (proc_get_status($worker['process'])['running']) {
                    proc_terminate($worker['process']);
                }
                proc_close($worker['process']);
            }
            foreach (['stdout', 'stderr'] as $stream) {
                if (isset($worker[$stream])) {
                    @unlink($worker[$stream]);
                }
            }
        }
        parent::tearDown();
    }

    public function test_mysql_serializes_different_key_retries_and_does_not_repeat_success_effects(): void
    {
        $servicePath = realpath((string) (new \ReflectionClass(ErpBatchService::class))->getFileName());
        $expectedServicePath = realpath(base_path('Modules/Admin/app/Services/ErpBatchService.php'));
        $this->assertSame($expectedServicePath, $servicePath, 'R17 must exercise the ErpBatchService source from this R02 candidate.');
        $batch = ErpBatch::where('batch_id', $this->batchId)->firstOrFail();
        $operation = Operation::findOrFail($this->operationId);
        $before = [
            'amount' => (int) $operation->amount,
            'batch_operation_count' => (int) $batch->operation_count,
            'approval_count' => \Illuminate\Support\Facades\DB::table('asab_approval_steps')->where('operation_id', $operation->id)->count(),
            'operation_count' => Operation::count(),
        ];

        $directory = (string) getenv('R17_WAVE7_EVIDENCE_DIR');
        if ($directory === '' || ! is_dir($directory)) {
            $this->fail('SAFETY GUARD BLOCKED: R17 evidence directory is unavailable.');
        }
        $runId = (string) Str::uuid();
        putenv('R17_WAVE7_RUN_ID='.$runId);
        $barrier = $directory.DIRECTORY_SEPARATOR.'barrier-'.$runId;
        if (! mkdir($barrier, 0700, true)) {
            $this->fail('Could not create the R17 test barrier.');
        }

        $first = $this->spawnRetryWorker('first', $barrier, 'head', $this->users['head']['token'], 'r17-key-head-'.Str::uuid());
        $this->awaitFile($barrier.'/first.ready', $first, 90);
        file_put_contents($barrier.'/release-first', 'release');
        $this->awaitFile($barrier.'/first.connector-entered', $first, 90);

        // The first process is deliberately held inside the synthetic connector
        // while its transaction owns the batch row. The second request has a
        // distinct user and idempotency key; its independent MySQL connection
        // must reach the same row lock before the first is released.
        $second = $this->spawnRetryWorker('second', $barrier, 'admin', $this->users['admin']['token'], 'r17-key-admin-'.Str::uuid());
        $this->awaitFile($barrier.'/second.ready', $second, 90);
        $firstReady = json_decode((string) file_get_contents($barrier.'/first.ready'), true, 512, JSON_THROW_ON_ERROR);
        $secondReady = json_decode((string) file_get_contents($barrier.'/second.ready'), true, 512, JSON_THROW_ON_ERROR);
        $secondState = $this->awaitSecondRequestState(
            $barrier,
            (int) $secondReady['connection_id'],
            (int) $firstReady['connection_id'],
            $second
        );
        $firstStillHeld = proc_get_status($first['process'])['running'] && ! is_file($barrier.'/release-first-connector');
        file_put_contents($barrier.'/release-first-connector', 'release');
        $firstResponse = $this->finishWorker($first);
        $secondResponse = $this->finishWorker($second);
        $third = $this->spawnRetryWorker('third', $barrier, 'admin', $this->users['admin']['token'], 'r17-key-admin-success-replay-'.Str::uuid());
        $this->awaitFile($barrier.'/third.ready', $third, 90);
        $thirdResponse = $this->finishWorker($third);

        $connectorCalls = $this->readJsonLines($barrier.'/connector-calls.jsonl');
        $completionEvents = $this->readJsonLines($barrier.'/completion-events.jsonl');
        $erpApprovalCount = \Illuminate\Support\Facades\DB::table('asab_approval_steps')->where('operation_id', $operation->id)->where('stage_id', 'erp')->count();
        $operationAfter = $operation->fresh();
        $batchAfter = $batch->fresh();
        $observation = [
            'schema' => \Illuminate\Support\Facades\DB::connection()->getDatabaseName(),
            'mysql_server' => (string) \Illuminate\Support\Facades\DB::selectOne('SELECT VERSION() AS version')->version,
            'connection_ids' => [(int) $firstResponse['connection_id'], (int) $secondResponse['connection_id']],
            'idempotency_key_hashes' => [$firstResponse['idempotency_key_sha256'], $secondResponse['idempotency_key_sha256']],
            'roles' => [$firstResponse['role'], $secondResponse['role']],
            'service_source' => ['path' => $servicePath, 'sha256' => hash_file('sha256', (string) $servicePath)],
            'batch_id' => $batch->batch_id,
            'second_request_state_while_first_connector_held' => $secondState,
            'first_request_still_held_before_release' => $firstStillHeld,
            'responses' => [$firstResponse, $secondResponse, $thirdResponse],
            'connector_calls' => $connectorCalls,
            'completion_events' => $completionEvents,
            'erp_approval_step_count' => $erpApprovalCount,
            'operation_amount_before' => $before['amount'],
            'operation_amount_after' => (int) $operationAfter->amount,
            'batch_status_after' => $batchAfter->status,
            'batch_membership_operation_ids_after' => \Illuminate\Support\Facades\DB::table('asab_erp_batch_operations')->where('batch_id', $batch->id)->pluck('operation_id')->map(fn ($id) => (string) $id)->values()->all(),
        ];
        file_put_contents($directory.'/r17-race-observation-'.$runId.'.json', json_encode($observation, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        $this->assertSame(200, $firstResponse['http_status']);
        $this->assertSame('exported', $firstResponse['body']['status'] ?? null);
        $this->assertCount(1, $connectorCalls, 'Exactly one synthetic connector call is permitted for the concurrent retry.');
        $this->assertSame(409, $secondResponse['http_status']);
        $this->assertContains($secondResponse['body']['error']['code'] ?? null, ['BATCH_NOT_FAILED', 'BATCH_NOT_EXPORTABLE']);
        $this->assertSame(409, $thirdResponse['http_status'], 'A later retry of a successful batch must be rejected.');
        $this->assertSame('BATCH_NOT_FAILED', $thirdResponse['body']['error']['code'] ?? null);
        $this->assertCount(1, $completionEvents, 'Exactly one completion notification is permitted.');
        $this->assertSame(1, $erpApprovalCount);

        $this->assertTrue((bool) $operationAfter->erp_posted);
        $this->assertSame($batch->batch_id, $operationAfter->erp_batch_id);
        $this->assertSame('exported', $batchAfter->status);
        $this->assertSame($before['amount'], (int) $operationAfter->amount, 'Export retry must not change the source financial amount.');
        $this->assertSame($before['batch_operation_count'], (int) $batchAfter->operation_count);
        $this->assertSame($before['operation_count'], Operation::count(), 'Retry must not create financial operations.');
        $this->assertCount(2, array_unique([(int) $firstResponse['connection_id'], (int) $secondResponse['connection_id']]));

        $observation['service_source'] = ['path' => $servicePath, 'sha256' => hash_file('sha256', (string) $servicePath)];
        file_put_contents($directory.'/r17-race-observation-'.$runId.'.json', json_encode($observation, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    }

    public function test_mysql_admin_export_serializes_competing_posts_for_the_same_ready_batch(): void
    {
        $servicePath = realpath((string) (new \ReflectionClass(ErpBatchService::class))->getFileName());
        $this->assertSame(realpath(base_path('Modules/Admin/app/Services/ErpBatchService.php')), $servicePath);
        ErpBatch::where('batch_id', $this->batchId)->update(['status' => 'ready']);
        $batch = ErpBatch::where('batch_id', $this->batchId)->firstOrFail();
        $operation = Operation::findOrFail($this->operationId);
        $amountBefore = (int) $operation->amount;
        $directory = (string) getenv('R17_WAVE7_EVIDENCE_DIR');
        if ($directory === '' || ! is_dir($directory)) {
            $this->fail('SAFETY GUARD BLOCKED: R17 evidence directory is unavailable.');
        }
        $runId = (string) Str::uuid();
        putenv('R17_WAVE7_RUN_ID='.$runId);
        $barrier = $directory.DIRECTORY_SEPARATOR.'barrier-'.$runId;
        if (! mkdir($barrier, 0700, true)) {
            $this->fail('Could not create the R17 export barrier.');
        }

        $first = $this->spawnRetryWorker('first', $barrier, 'admin', $this->users['admin']['token'], 'r17-admin-export-one-'.Str::uuid(), 'admin_export');
        $this->awaitFile($barrier.'/first.ready', $first, 90);
        file_put_contents($barrier.'/release-first', 'release');
        $this->awaitFile($barrier.'/first.connector-entered', $first, 90);
        $second = $this->spawnRetryWorker('second', $barrier, 'admin', $this->users['admin']['token'], 'r17-admin-export-two-'.Str::uuid(), 'admin_export');
        $this->awaitFile($barrier.'/second.ready', $second, 90);
        $firstReady = json_decode((string) file_get_contents($barrier.'/first.ready'), true, 512, JSON_THROW_ON_ERROR);
        $secondReady = json_decode((string) file_get_contents($barrier.'/second.ready'), true, 512, JSON_THROW_ON_ERROR);
        $secondState = $this->awaitSecondRequestState($barrier, (int) $secondReady['connection_id'], (int) $firstReady['connection_id'], $second);
        $firstStillHeld = proc_get_status($first['process'])['running'] && ! is_file($barrier.'/release-first-connector');
        file_put_contents($barrier.'/release-first-connector', 'release');
        $firstResponse = $this->finishWorker($first);
        $secondResponse = $this->finishWorker($second);

        $connectorCalls = $this->readJsonLines($barrier.'/connector-calls.jsonl');
        $completionEvents = $this->readJsonLines($barrier.'/completion-events.jsonl');
        $approvalCount = \Illuminate\Support\Facades\DB::table('asab_approval_steps')->where('operation_id', $operation->id)->where('stage_id', 'erp')->count();
        $after = $operation->fresh();
        $observation = [
            'mode' => 'admin_export', 'schema' => \Illuminate\Support\Facades\DB::connection()->getDatabaseName(),
            'mysql_server' => (string) \Illuminate\Support\Facades\DB::selectOne('SELECT VERSION() AS version')->version,
            'service_source' => ['path' => $servicePath, 'sha256' => hash_file('sha256', (string) $servicePath)],
            'batch_id' => $batch->batch_id, 'connection_ids' => [(int) $firstResponse['connection_id'], (int) $secondResponse['connection_id']],
            'idempotency_key_hashes' => [$firstResponse['idempotency_key_sha256'], $secondResponse['idempotency_key_sha256']],
            'second_request_state_while_first_connector_held' => $secondState, 'first_request_still_held_before_release' => $firstStillHeld,
            'responses' => [$firstResponse, $secondResponse], 'connector_calls' => $connectorCalls, 'completion_events' => $completionEvents,
            'erp_approval_step_count' => $approvalCount, 'operation_amount_before' => $amountBefore,
            'operation_amount_after' => (int) $after->amount, 'batch_status_after' => $batch->fresh()->status,
        ];
        file_put_contents($directory.'/r17-admin-export-observation-'.$runId.'.json', json_encode($observation, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        $this->assertSame(200, $firstResponse['http_status']);
        $this->assertSame(['exported' => [$batch->batch_id], 'failed' => [], 'count' => 1], $firstResponse['body']);
        $this->assertSame(409, $secondResponse['http_status']);
        $this->assertSame('BATCH_NOT_EXPORTABLE', $secondResponse['body']['error']['code'] ?? null);
        $this->assertCount(1, $connectorCalls);
        $this->assertCount(1, $completionEvents);
        $this->assertSame(1, $approvalCount);
        $this->assertSame($amountBefore, (int) $after->amount);
        $this->assertSame(2, count(array_unique([(int) $firstResponse['connection_id'], (int) $secondResponse['connection_id']])));
    }

    public function test_mysql_concurrent_create_export_does_not_rebatch_a_successfully_exported_operation(): void
    {
        $servicePath = realpath((string) (new \ReflectionClass(ErpBatchService::class))->getFileName());
        $this->assertSame(realpath(base_path('Modules/Admin/app/Services/ErpBatchService.php')), $servicePath);
        $oldBatch = ErpBatch::where('batch_id', $this->batchId)->firstOrFail();
        \Illuminate\Support\Facades\DB::table('asab_erp_batch_operations')->where('batch_id', $oldBatch->id)->delete();
        $oldBatch->delete();
        $operation = Operation::findOrFail($this->operationId);
        $this->assertFalse((bool) $operation->erp_posted);

        $directory = (string) getenv('R17_WAVE7_EVIDENCE_DIR');
        if ($directory === '' || ! is_dir($directory)) {
            $this->fail('SAFETY GUARD BLOCKED: R17 evidence directory is unavailable.');
        }
        $runId = (string) Str::uuid();
        putenv('R17_WAVE7_RUN_ID='.$runId);
        $barrier = $directory.DIRECTORY_SEPARATOR.'barrier-'.$runId;
        if (! mkdir($barrier, 0700, true)) {
            $this->fail('Could not create the R17 create/export barrier.');
        }

        $first = $this->spawnRetryWorker('first', $barrier, 'head', $this->users['head']['token'], 'r17-create-export-one-'.Str::uuid(), 'head_create_export');
        $this->awaitFile($barrier.'/first.ready', $first, 90);
        file_put_contents($barrier.'/release-first', 'release');
        $this->awaitFile($barrier.'/first.connector-entered', $first, 90);
        $second = $this->spawnRetryWorker('second', $barrier, 'head', $this->users['head']['token'], 'r17-create-export-two-'.Str::uuid(), 'head_create_export');
        $this->awaitFile($barrier.'/second.ready', $second, 90);
        $firstReady = json_decode((string) file_get_contents($barrier.'/first.ready'), true, 512, JSON_THROW_ON_ERROR);
        $secondReady = json_decode((string) file_get_contents($barrier.'/second.ready'), true, 512, JSON_THROW_ON_ERROR);
        $secondState = $this->awaitSecondRequestState($barrier, (int) $secondReady['connection_id'], (int) $firstReady['connection_id'], $second);
        $firstStillHeld = proc_get_status($first['process'])['running'] && ! is_file($barrier.'/release-first-connector');
        file_put_contents($barrier.'/release-first-connector', 'release');
        $firstResponse = $this->finishWorker($first);
        $secondResponse = $this->finishWorker($second);

        $batches = ErpBatch::where('company_id', $this->companyId)->where('module_key', 'sales')->get();
        $batchIds = $batches->pluck('batch_id')->map(fn ($id) => (string) $id)->values()->all();
        $memberships = \Illuminate\Support\Facades\DB::table('asab_erp_batch_operations')
            ->whereIn('batch_id', $batches->pluck('id'))->where('operation_id', $operation->id)->count();
        $connectorCalls = $this->readJsonLines($barrier.'/connector-calls.jsonl');
        $completionEvents = $this->readJsonLines($barrier.'/completion-events.jsonl');
        $approvalCount = \Illuminate\Support\Facades\DB::table('asab_approval_steps')->where('operation_id', $operation->id)->where('stage_id', 'erp')->count();
        $after = $operation->fresh();
        $observation = [
            'mode' => 'head_create_export', 'schema' => \Illuminate\Support\Facades\DB::connection()->getDatabaseName(),
            'mysql_server' => (string) \Illuminate\Support\Facades\DB::selectOne('SELECT VERSION() AS version')->version,
            'service_source' => ['path' => $servicePath, 'sha256' => hash_file('sha256', (string) $servicePath)],
            'operation_id' => $operation->id, 'connection_ids' => [(int) $firstResponse['connection_id'], (int) $secondResponse['connection_id']],
            'idempotency_key_hashes' => [$firstResponse['idempotency_key_sha256'], $secondResponse['idempotency_key_sha256']],
            'second_request_state_while_first_connector_held' => $secondState, 'first_request_still_held_before_release' => $firstStillHeld,
            'responses' => [$firstResponse, $secondResponse], 'connector_calls' => $connectorCalls, 'completion_events' => $completionEvents,
            'erp_approval_step_count' => $approvalCount, 'operation_amount_before' => (int) $operation->amount,
            'operation_amount_after' => (int) $after->amount, 'operation_erp_posted_after' => (bool) $after->erp_posted,
            'operation_erp_batch_id_after' => $after->erp_batch_id, 'batch_ids_after' => $batchIds, 'batch_memberships_for_operation' => $memberships,
            'batch_statuses_after' => $batches->pluck('status')->values()->all(),
        ];
        file_put_contents($directory.'/r17-create-export-observation-'.$runId.'.json', json_encode($observation, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        $this->assertSame(201, $firstResponse['http_status']);
        $this->assertSame('exported', $firstResponse['body']['status'] ?? null);
        $this->assertSame(2, count(array_unique([(int) $firstResponse['connection_id'], (int) $secondResponse['connection_id']])));
        $this->assertSame('innodb_relevant_row_lock_wait', $secondState['kind'] ?? null);
        $this->assertSame('asab_operations', $secondState['lock']['object_name'] ?? null);
        $this->assertContains($secondResponse['http_status'], [409, 422]);
        $this->assertContains($secondResponse['body']['error']['code'] ?? null, ['NO_ELIGIBLE_OPS', 'BATCH_NOT_EXPORTABLE']);
        $this->assertCount(1, $connectorCalls, 'Concurrent selection must not export the same operation twice.');
        $this->assertCount(1, $completionEvents);
        $this->assertSame(1, $approvalCount);
        $this->assertTrue((bool) $after->erp_posted);
        $this->assertSame(11500, (int) $after->amount);
        $this->assertSame(1, $batches->count(), 'Concurrent create/export must not leave a duplicate batch for the same source operation.');
        $this->assertSame(1, $memberships);
    }

    private function assertIsolatedMySql(): void
    {
        if (getenv('R17_WAVE7_MYSQL_TESTS') !== '1') {
            $this->markTestSkipped('NOT_RUN: requires the R17 disposable MySQL runner.');
        }
        $connection = \Illuminate\Support\Facades\DB::connection();
        $schema = (string) $connection->getDatabaseName();
        $host = (string) $connection->getConfig('host');
        $port = (string) $connection->getConfig('port');
        if ($connection->getDriverName() !== 'mysql'
            || $host !== '127.0.0.1'
            || $port !== (string) getenv('R17_WAVE7_MYSQL_PORT')
            || preg_match('/^assab_wave7_r17_[a-z0-9]+$/', $schema) !== 1
            || $schema !== (string) getenv('R17_WAVE7_MYSQL_DATABASE')) {
            throw new \LogicException("SAFETY GUARD BLOCKED: refusing R17 database target '{$host}:{$port}/{$schema}'.");
        }
        $meta = $connection->getPdo()->query('SELECT CONNECTION_ID() AS cid, DATABASE() AS db_name, VERSION() AS version, @@server_uuid AS server_uuid, @@default_storage_engine AS engine')->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame($schema, (string) ($meta['db_name'] ?? ''));
        $this->assertMatchesRegularExpression('/^8\.4\.3(?:\b|$)/', (string) ($meta['version'] ?? ''));
        $this->assertSame((string) getenv('R17_WAVE7_MYSQL_SERVER_UUID'), (string) ($meta['server_uuid'] ?? ''));
        $this->assertSame('InnoDB', (string) ($meta['engine'] ?? ''));
    }

    private function createFailedBatch(): void
    {
        $tag = bin2hex(random_bytes(5));
        $company = AsabCompany::create(['name' => 'Wave7 R17 '.$tag, 'plan' => 'Professional', 'status' => 'active']);
        $this->companyId = (string) $company->id;
        $brand = AsabBrand::create(['company_id' => $company->id, 'name' => 'Wave7 R17 brand '.$tag, 'sub_status' => 'active', 'status' => 'active']);
        $branch = Branch::factory()->create(['name' => 'W7-R17-'.$tag, 'asab_company_id' => $company->id, 'asab_brand_id' => $brand->id]);
        foreach (['head', 'admin'] as $role) {
            $user = AsabUser::create([
                'company_id' => $company->id, 'branch_id' => $branch->id,
                'name' => 'Wave7 R17 '.$role, 'email' => 'wave7-r17-'.$role.'-'.$tag.'@test.local',
                'password' => 'synthetic-test-password', 'status' => 'active',
            ]);
            AsabUserRole::create(['user_id' => $user->id, 'role_key' => $role, 'scope' => 'all', 'branch_ids' => []]);
            CompanyUser::create(['company_id' => $company->id, 'user_id' => $user->id, 'role_key' => $role, 'status' => 'active']);
            $this->users[$role] = ['user' => $user, 'token' => $user->createToken('wave7-r17-'.$role)->plainTextToken];
        }

        $operation = Operation::create([
            'public_id' => strtoupper(Str::random(12)), 'company_id' => $company->id, 'branch_id' => $branch->id,
            'module_key' => 'sales', 'amount' => 11500, 'match' => 'exact', 'status' => Operation::STATUS_FINAL,
            'erp_posted' => false, 'operation_date' => now()->toDateString(),
        ]);
        $this->operationId = (string) $operation->id;
        $service = app(ErpBatchService::class);
        $batch = $service->addToReadyBatch($operation, $this->users['head']['user']);
        config()->set('asab.erp.force_fail', true);
        $failed = $service->exportBatch($batch, $this->users['head']['user']);
        $this->assertSame('failed', $failed->status);
        $this->batchId = (string) $failed->batch_id;
        config()->set('asab.erp.force_fail', false);
    }

    private function spawnRetryWorker(string $name, string $barrier, string $role, string $token, string $key, string $mode = 'retry'): array
    {
        $stdout = tempnam(sys_get_temp_dir(), 'r17-out-');
        $stderr = tempnam(sys_get_temp_dir(), 'r17-err-');
        $workerIni = getenv('PHPRC');
        if (! is_string($workerIni) || ! is_file($workerIni)) {
            $this->fail('SAFETY GUARD BLOCKED: isolated worker PHP INI is unavailable.');
        }
        $input = [
            'name' => $name, 'role' => $role, 'token' => $token, 'key' => $key,
            'batch_id' => $this->batchId, 'operation_id' => $this->operationId, 'barrier' => $barrier, 'mode' => $mode, 'run_id' => substr(basename($barrier), strlen('barrier-')),
        ];
        file_put_contents((string) getenv('R17_WAVE7_EVIDENCE_DIR').'/worker-spawns.jsonl', json_encode([
            'name' => $name, 'mode' => $mode, 'role' => $role, 'batch_id' => $this->batchId,
            'key_sha256' => hash('sha256', $key), 'worker_script' => base_path('tests/Support/ErpBatchRetryMySqlWorker.php'),
            'worker_script_sha256' => hash_file('sha256', base_path('tests/Support/ErpBatchRetryMySqlWorker.php')),
            'worker_ini' => realpath($workerIni), 'barrier' => $barrier,
        ], JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX);
        $process = proc_open([
            PHP_BINARY, '-c', $workerIni, base_path('tests/Support/ErpBatchRetryMySqlWorker.php'),
            json_encode($input, JSON_THROW_ON_ERROR),
        ], [0 => ['pipe', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']],
            $pipes, base_path(), null, ['bypass_shell' => true]);
        $this->assertIsResource($process);
        $initialStatus = proc_get_status($process);
        fclose($pipes[0]);
        $pid = (int) ($initialStatus['pid'] ?? 0);
        $worker = compact('process', 'stdout', 'stderr', 'name', 'key', 'pid');
        $this->workers[] = $worker;
        file_put_contents((string) getenv('R17_WAVE7_EVIDENCE_DIR').'/worker-pids.jsonl', json_encode([
            'name' => $name, 'pid' => $pid, 'created_at' => gmdate('c'),
        ], JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX);
        return $worker;
    }

    private function awaitFile(string $path, array $worker, int $timeout = 30): void
    {
        $deadline = microtime(true) + $timeout;
        while (! is_file($path)) {
            if (! proc_get_status($worker['process'])['running']) {
                $this->preserveWorkerDiagnostics($worker);
                $this->fail('Worker exited before '.$path.': '.file_get_contents($worker['stderr']).file_get_contents($worker['stdout']));
            }
            if (microtime(true) >= $deadline) {
                $this->preserveWorkerDiagnostics($worker);
                $this->fail('Timed out waiting for '.$path.': '.file_get_contents($worker['stderr']).file_get_contents($worker['stdout']));
            }
            usleep(10000);
        }
    }

    private function awaitSecondRequestState(string $barrier, int $waiting, int $blocking, array $worker): array
    {
        $deadline = microtime(true) + 60;
        do {
            $rows = \Illuminate\Support\Facades\DB::select(
                'SELECT waiting.PROCESSLIST_ID AS waiting_connection_id, blocking.PROCESSLIST_ID AS blocking_connection_id,
                        requested.OBJECT_SCHEMA AS object_schema, requested.OBJECT_NAME AS object_name,
                        requested.INDEX_NAME AS index_name, requested.LOCK_TYPE AS lock_type,
                        requested.LOCK_MODE AS lock_mode, requested.LOCK_STATUS AS lock_status, requested.LOCK_DATA AS lock_data
                   FROM performance_schema.data_lock_waits AS waits
                   JOIN performance_schema.threads AS waiting ON waiting.THREAD_ID = waits.REQUESTING_THREAD_ID
                   JOIN performance_schema.threads AS blocking ON blocking.THREAD_ID = waits.BLOCKING_THREAD_ID
                   JOIN performance_schema.data_locks AS requested ON requested.ENGINE = waits.ENGINE
                    AND requested.ENGINE_LOCK_ID = waits.REQUESTING_ENGINE_LOCK_ID
                  WHERE waiting.PROCESSLIST_ID = ? AND blocking.PROCESSLIST_ID = ?
                    AND requested.OBJECT_NAME IN (?, ?)',
                [$waiting, $blocking, 'asab_erp_batches', 'asab_operations']
            );
            if ($rows !== []) {
                return ['kind' => 'innodb_relevant_row_lock_wait', 'lock' => (array) $rows[0]];
            }
            if (is_file($barrier.'/second.connector-entered')) {
                return ['kind' => 'second_connector_entered_before_first_release'];
            }
            $requestStarted = $barrier.'/second.request-started';
            if (is_file($requestStarted)) {
                $marker = json_decode((string) file_get_contents($requestStarted), true);
                if (microtime(true) - (float) ($marker['at_epoch'] ?? microtime(true)) >= 1.0) {
                    return ['kind' => 'second_request_in_flight_no_matching_row_wait_observed', 'request' => $marker];
                }
            }
            $workerStatus = proc_get_status($worker['process']);
            if (! $workerStatus['running']) {
                $this->workerExitCodes[$worker['name']] = (int) $workerStatus['exitcode'];
                return [
                    'kind' => 'second_worker_exited_before_lock_wait_or_connector',
                    'exit_code' => $workerStatus['exitcode'],
                ];
            }
            if (microtime(true) >= $deadline) {
                $this->fail('Timed out waiting for the second request to block on the ERP batch row.');
            }
            usleep(10000);
        } while (true);
    }

    private function finishWorker(array $worker): array
    {
        $deadline = microtime(true) + 40;
        $exit = $this->workerExitCodes[$worker['name']] ?? null;
        do {
            $status = proc_get_status($worker['process']);
            if (! $status['running']) {
                $exit ??= (int) $status['exitcode'];
                break;
            }
            if (microtime(true) >= $deadline) {
                proc_terminate($worker['process']);
                $this->fail('ERP retry worker timed out: '.file_get_contents($worker['stderr']));
            }
            usleep(10000);
        } while (true);
        $closed = proc_close($worker['process']);
        $actualExit = $exit === null || $exit === -1 ? $closed : $exit;
        $evidenceDir = (string) getenv('R17_WAVE7_EVIDENCE_DIR');
        file_put_contents($evidenceDir.'/worker-'.$worker['name'].'-stdout.log', (string) file_get_contents($worker['stdout']));
        file_put_contents($evidenceDir.'/worker-'.$worker['name'].'-stderr.log', (string) file_get_contents($worker['stderr']));
        $stdout = (string) file_get_contents($worker['stdout']);
        $body = json_decode($stdout, true);
        $this->assertIsArray($body, 'ERP retry worker did not produce JSON; exit='.$actualExit.' stderr='.(string) file_get_contents($worker['stderr']).' stdout='.$stdout);
        $body['worker_process_exit_code'] = $actualExit;
        return $body;
    }

    private function readJsonLines(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }
        return array_map(static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            array_values(array_filter(file($path, FILE_IGNORE_NEW_LINES) ?: [])));
    }

    private function preserveWorkerDiagnostics(array $worker): void
    {
        $evidenceDir = (string) getenv('R17_WAVE7_EVIDENCE_DIR');
        foreach (['stdout', 'stderr'] as $stream) {
            if (isset($worker[$stream]) && is_file($worker[$stream])) {
                file_put_contents($evidenceDir.'/worker-'.$worker['name'].'-'.$stream.'.log', (string) file_get_contents($worker[$stream]));
            }
        }
        $runId = (string) getenv('R17_WAVE7_RUN_ID');
        $trace = $evidenceDir.'/barrier-'.$runId.'/'.$worker['name'].'.stages.log';
        if (is_file($trace)) {
            copy($trace, $evidenceDir.'/worker-'.$worker['name'].'-stages.log');
        }
        $status = is_resource($worker['process']) ? proc_get_status($worker['process']) : [];
        file_put_contents($evidenceDir.'/worker-'.$worker['name'].'-process-status.json', json_encode([
            'pid' => $worker['pid'], 'running_at_capture' => $status['running'] ?? null,
            'exit_code_at_capture' => $status['exitcode'] ?? null,
            'worker_script' => base_path('tests/Support/ErpBatchRetryMySqlWorker.php'),
            'captured_at' => gmdate('c'),
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    }
}
