<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AssetDraft;
use Modules\Admin\Models\Asset;
use Modules\Admin\Models\AssetCustodyTransfer;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Employee;
use Modules\Admin\Models\EmployeeMovement;
use Modules\Admin\Services\AssetDraftService;
use Modules\Branch\Models\Branch;
use Modules\FixedAssets\Models\ReceiveSession;
use Modules\FixedAssets\Models\FixedAssetIncident;
use Modules\FixedAssets\Models\PendingReceipt;
use Modules\FixedAssets\Models\TransferDisposalItem;
use Modules\FixedAssets\Models\TransferDisposalRequest;
use Modules\FixedAssets\Services\ReceiveAssetsService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsFixedAssetsTransfer;
use Tests\Support\FixedAssetsMysqlTestDatabase;
use Tests\TestCase;

class FixedAssetsMysqlConcurrencyTest extends TestCase
{
    use BuildsFixedAssetsTransfer;

    #[DataProvider('unsafeDatabases')]
    public function test_rejects_unsafe_test_database_configuration(array $override, string $environment): void
    {
        $schema = 'assab_fa_r3_test_0123456789ab';
        $config = $override + ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3321, 'database' => $schema, 'username' => $schema];

        $this->expectException(\RuntimeException::class);
        FixedAssetsMysqlTestDatabase::verify($config, $environment, $schema, 'a12f0f44-5555-aaaa-aaaa-123456789abc');
    }

    public static function unsafeDatabases(): array
    {
        return [
            'application environment' => [[], 'production'],
            'other schema' => [['database' => 'assab'], 'testing'],
            'unscoped login' => [['username' => 'root'], 'testing'],
            'remote host' => [['host' => 'db.internal'], 'testing'],
            'override URL' => [['url' => 'mysql://localhost/assab'], 'testing'],
            'split connection' => [['write' => ['host' => 'db.internal']], 'testing'],
            'sqlite file' => [['driver' => 'sqlite'], 'testing'],
        ];
    }

    public function test_mysql_stage4_populated_migration_preserves_legacy_rows(): void
    {
        if (config('database.default') === 'sqlite' && config('database.connections.sqlite.database') === ':memory:'
            && ! config('database.connections.sqlite.url') && getenv('FA_R3_MYSQL_DATABASE') === false) {
            $this->markTestSkipped('Requires a provisioned disposable MySQL 8.4 schema.');
        }
        FixedAssetsMysqlTestDatabase::assertIsolated();
        [$asset, $manager, , , , $brand] = $this->transferFixture();
        $legacy = \Modules\FixedAssets\Models\ModificationRequest::create([
            'asset_id' => $asset->id, 'branch_id' => $manager->branch_id, 'requested_by_id' => $manager->id,
            'reason' => 'Legacy record', 'next_action' => 'halt', 'new_status' => 'problem',
            'approval_request_owner_note' => 'Legacy evidence', 'status' => 'approved',
        ]);
        $employee = Employee::create([
            'company_id' => $brand->company_id, 'branch_id' => $manager->branch_id,
            'emp_number' => 'FA4-MIGRATION', 'name' => 'Legacy employee', 'role' => 'staff', 'status' => 'active',
        ]);
        $movement = EmployeeMovement::create([
            'employee_id' => $employee->id, 'movement_date' => now(), 'description' => 'Legacy entry',
            'amount' => 123, 'category' => 'advance', 'movement_type' => 'debit',
        ]);
        $migration = require base_path('Modules/FixedAssets/database/migrations/2026_11_30_000003_create_fixed_asset_incidents.php');
        $movementSnapshot = $movement->fresh()->getAttributes();
        $legacySnapshot = $legacy->fresh()->getAttributes();
        $assetSnapshot = $asset->fresh()->getAttributes();
        $migration->down();
        $this->assertFalse(Schema::hasTable('fixed_asset_incidents'));
        $this->assertFalse(Schema::hasColumn('asab_employee_movements', 'fixed_asset_incident_id'));
        $this->assertFalse(Schema::hasColumn('fixed_asset_modification_requests', 'incident_id'));
        $this->assertSame(123, $movement->fresh()->amount);
        $migration->up();
        $this->assertTrue(Schema::hasTable('fixed_asset_incidents'));
        $this->assertEquals($movementSnapshot, $movement->fresh()->getAttributes());
        $this->assertEquals($legacySnapshot, $legacy->fresh()->getAttributes());
        $this->assertEquals($assetSnapshot, $asset->fresh()->getAttributes());
        $this->assertTrue(Schema::hasIndex('asab_employee_movements', ['fixed_asset_incident_id'], 'unique'));
    }

    public function test_mysql_stage4_owner_sessions_serialize_and_roll_back(): void
    {
        if (config('database.default') === 'sqlite' && config('database.connections.sqlite.database') === ':memory:'
            && ! config('database.connections.sqlite.url') && getenv('FA_R3_MYSQL_DATABASE') === false) {
            $this->markTestSkipped('Requires a provisioned disposable MySQL 8.4 schema.');
        }
        FixedAssetsMysqlTestDatabase::assertIsolated();
        Storage::fake('local');
        [$asset, $manager, , , $owner, $brand] = $this->transferFixture();
        $employee = Employee::create([
            'company_id' => $brand->company_id, 'branch_id' => $manager->branch_id,
            'emp_number' => 'FA4-MYSQL', 'name' => 'Responsible employee', 'role' => 'staff', 'status' => 'active',
        ]);
        $record = Asset::create([
            'company_id' => $brand->company_id, 'branch_id' => $manager->branch_id, 'public_id' => 'FA4-'.Str::random(10),
            'name' => $asset->name, 'category' => 'equipment', 'status' => 'confirmed', 'cost' => 12345,
            'book_value' => 7000, 'original_value_documented' => true, 'custodian_employee_id' => $employee->id,
        ]);
        $asset->update(['asab_asset_id' => $record->id]);
        $this->actingAs($manager, 'sanctum');
        $report = $this->post('/api/v1/branch-manager/fixed-assets/requests/modifications', [
            'asset_id' => $asset->id, 'new_status' => 'problem', 'reason' => 'Damage',
            'done_actions' => ['initial_check'], 'next_action' => 'halt', 'approval_request_owner_note' => 'Evidence attached',
            'incident_kind' => 'damage', 'attachment' => UploadedFile::fake()->image('evidence.png'),
        ], ['Accept' => 'application/json'])->assertCreated();
        $id = $report->json('data.id');
        $incidentId = $report->json('data.incident_id');
        $path = "/api/brand-owner/fixed-assets/requests/modification/{$id}/incident-decision";
        $this->actingAs($owner, 'sanctum');
        $decision = ['decision' => 'charge', 'reason' => 'Documented damage'];

        [$first, $second] = $this->race(
            fn () => $this->postJson($path, $decision)->assertOk()->json('data.decision'),
            ['asset_incident_decide', $owner->id, $id, $decision],
            rollback: true,
        );
        $this->assertSame('charge', $first);
        $this->assertSame('200:charge', $second);
        $this->assertSame(1, EmployeeMovement::where('fixed_asset_incident_id', $incidentId)->count());
        $this->assertSame(12345, EmployeeMovement::where('fixed_asset_incident_id', $incidentId)->sole()->amount);
        $this->assertSame(2, FixedAssetIncident::findOrFail($incidentId)->timelines()->count());
        [$retried, $conflict] = $this->race(
            fn () => $this->postJson($path, $decision)->assertOk()->json('data.decision'),
            ['asset_incident_decide', $owner->id, $id, [...$decision, 'reason' => 'Different reason']],
        );
        $this->assertSame('charge', $retried);
        $this->assertSame('409:FIXED_ASSET_INCIDENT_ALREADY_DECIDED', $conflict);

        $secondReport = $this->actingAs($manager, 'sanctum')->post('/api/v1/branch-manager/fixed-assets/requests/modifications', [
            'asset_id' => $asset->id, 'new_status' => 'problem', 'reason' => 'Separate documented occurrence',
            'done_actions' => ['initial_check'], 'next_action' => 'halt', 'approval_request_owner_note' => 'Evidence attached',
            'incident_kind' => 'damage', 'incident_previous_id' => $incidentId,
            'attachment' => UploadedFile::fake()->image('second-evidence.png'),
        ], ['Accept' => 'application/json'])->assertCreated();
        $secondIncident = FixedAssetIncident::findOrFail($secondReport->json('data.incident_id'));
        $secondPath = '/api/brand-owner/fixed-assets/requests/modification/'.$secondReport->json('data.id').'/incident-decision';
        $failLedger = true;
        EmployeeMovement::creating(function (EmployeeMovement $movement) use ($secondIncident, &$failLedger) {
            if ($failLedger && $movement->fixed_asset_incident_id === $secondIncident->id) {
                throw new \RuntimeException('Forced MySQL ledger write failure');
            }
        });
        $this->actingAs($owner, 'sanctum')->postJson($secondPath, $decision)->assertInternalServerError();
        $this->assertNull($secondIncident->fresh()->decision);
        $this->assertSame(1, $secondIncident->timelines()->count());
        $this->assertSame(0, EmployeeMovement::where('fixed_asset_incident_id', $secondIncident->id)->count());
        $failLedger = false;
        $this->postJson($secondPath, $decision)->assertOk();
        $this->assertSame(1, EmployeeMovement::where('fixed_asset_incident_id', $secondIncident->id)->count());
        $migration = require base_path('Modules/FixedAssets/database/migrations/2026_11_30_000003_create_fixed_asset_incidents.php');
        $this->expectExceptionMessage('Rolling back would remove fixed asset incident and ledger evidence.');
        $migration->down();
    }

    public function test_mysql_production_paths_serialize_retries_and_rollback(): void
    {
        if (config('database.default') === 'sqlite' && config('database.connections.sqlite.database') === ':memory:'
            && ! config('database.connections.sqlite.url') && getenv('FA_R3_MYSQL_DATABASE') === false) {
            $this->markTestSkipped('Requires a provisioned disposable R3 MySQL 8.4 schema.');
        }
        // Schema provisioning is external and guarded. This test never runs migrate:fresh.
        FixedAssetsMysqlTestDatabase::assertIsolated();
        [$asset, $sender, $recipient, , $owner, $brand, $receiptPayload] = $this->transferFixture();
        $transferPayload = [
            'type' => 'transfer_to_branch', 'branchId' => $recipient->branch_id,
            'assets' => [['assetId' => $asset->id, 'transferReason' => 'Concurrent creation']],
        ];
        [$item, $duplicate] = $this->race(
            fn () => $this->createTransfer($asset, $sender, $recipient),
            ['transfer', $sender->id, $asset->id, $transferPayload],
        );
        $this->assertSame('conflict', $duplicate);
        $this->assertSame(1, TransferDisposalItem::where('asset_id', $asset->id)->count());
        $this->assertSame(1, TransferDisposalRequest::where('requested_by_id', $sender->id)->count());

        $web = Asset::create([
            'company_id' => $brand->company_id, 'public_id' => 'R3-'.Str::random(10),
            'name' => 'R3 custody asset', 'branch_id' => $sender->branch_id, 'status' => 'confirmed',
        ]);
        $employee = Employee::create([
            'company_id' => $brand->company_id, 'branch_id' => $sender->branch_id,
            'emp_number' => 'R3-01', 'name' => 'Receiver', 'role' => 'staff', 'status' => 'active',
        ]);
        $accountant = AsabUser::create([
            'company_id' => $brand->company_id, 'name' => 'R3 Accountant', 'email' => fake()->unique()->safeEmail(),
            'password' => 'test-password', 'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $accountant->id, 'role_key' => 'accountant', 'scope' => 'all']);
        CompanyUser::create([
            'company_id' => $brand->company_id, 'user_id' => $accountant->id, 'role_key' => 'accountant', 'status' => 'active',
        ]);
        $custodyPayload = [
            'fromEmployeeId' => null, 'employeeId' => $employee->id,
            'reason' => 'Concurrent custody', 'requestKey' => (string) Str::uuid(),
        ];
        [$firstMovement, $retriedMovement] = $this->race(
            fn () => $this->actingAs($accountant, 'sanctum')
                ->postJson("/api/v1/accountant/assets/{$web->id}/custody-transfer", $custodyPayload)
                ->assertCreated()->json('id'),
            ['custody', $accountant->id, $web->id, $custodyPayload],
        );
        $this->assertSame($firstMovement, $retriedMovement);
        $this->assertSame($firstMovement, AssetCustodyTransfer::where('asset_id', $web->id)->sole()->id);
        $this->assertSame($employee->id, $web->fresh()->custodian_employee_id);
        $this->assertSame(1, $web->timelines()->where('event_type', 'transferred')->count());

        $asset->update(['asab_asset_id' => $web->id]);
        $this->approveTransfer($item, $sender, $recipient, $owner);
        [$firstSession, $replay] = $this->race(
            fn () => app(ReceiveAssetsService::class)->confirmSingle($item->id, 'from_branch', $receiptPayload, $recipient)['session_id'],
            ['receipt', $recipient->id, $item->id, $receiptPayload],
        );
        $this->assertSame('conflict', $replay);
        $this->assertSame($firstSession, ReceiveSession::where('received_by_id', $recipient->id)->sole()->id);
        $this->assertSame($recipient->id, $item->fresh()->received_by_id);
        $this->assertSame($recipient->branch_id, $asset->fresh()->branch_id);
        $this->assertSame($recipient->branch_id, $web->fresh()->branch_id);
        $this->assertSame($employee->id, AssetCustodyTransfer::where('source_transfer_item_id', $item->id)->sole()->from_employee_id);
        $this->assertSame(1, $asset->timelines()->where('event_type', 'received')->count());

        [$asset, $sender, $recipient, , $owner, , $receiptPayload] = $this->transferFixture();
        $item = $this->createTransfer($asset, $sender, $recipient);
        $this->approveTransfer($item, $sender, $recipient, $owner);
        [$rolledBackSession, $committedSession] = $this->race(
            fn () => app(ReceiveAssetsService::class)->confirmSingle($item->id, 'from_branch', $receiptPayload, $recipient)['session_id'],
            ['receipt', $recipient->id, $item->id, $receiptPayload],
            rollback: true,
        );
        $this->assertNotSame($rolledBackSession, $committedSession);
        $this->assertNull(ReceiveSession::find($rolledBackSession));
        $this->assertSame($committedSession, ReceiveSession::where('received_by_id', $recipient->id)->sole()->id);
        $this->assertSame($recipient->branch_id, $asset->fresh()->branch_id);
        $this->assertSame($recipient->id, $item->fresh()->received_by_id);
        $this->assertSame(1, $asset->timelines()->where('event_type', 'received')->count());
    }

    public function test_mysql_serializes_duplicate_draft_confirmation_and_exact_value_allocation(): void
    {
        if (config('database.default') === 'sqlite' && config('database.connections.sqlite.database') === ':memory:'
            && ! config('database.connections.sqlite.url') && getenv('FA_R3_MYSQL_DATABASE') === false) {
            $this->markTestSkipped('Requires a provisioned disposable R3 MySQL 8.4 schema.');
        }
        FixedAssetsMysqlTestDatabase::assertIsolated();
        $draft = $this->stage3Draft();

        [$assets, $replay] = $this->race(
            fn () => count(app(AssetDraftService::class)->confirm($draft)),
            ['asset_draft_confirm', '-', $draft->id, []],
        );
        $this->assertSame(4, $assets);
        $this->assertSame('conflict', $replay);
        $persisted = Asset::where('company_id', $draft->company_id)->get();
        $this->assertCount(4, $persisted);
        $this->assertSame(10001, (int) $persisted->sum('cost'));
        $this->assertTrue($persisted->every(fn (Asset $asset) => $asset->original_value_documented));
        $this->assertSame(4, PendingReceipt::whereIn('asab_asset_id', $persisted->pluck('id'))->count());
    }

    public function test_mysql_serializes_concurrent_draft_confirm_and_discard_in_both_orders(): void
    {
        if (config('database.default') === 'sqlite' && config('database.connections.sqlite.database') === ':memory:'
            && ! config('database.connections.sqlite.url') && getenv('FA_R3_MYSQL_DATABASE') === false) {
            $this->markTestSkipped('Requires a provisioned disposable R3 MySQL 8.4 schema.');
        }
        FixedAssetsMysqlTestDatabase::assertIsolated();

        $discardFirst = $this->stage3Draft();
        [$discardResult, $confirmAfterDiscard] = $this->race(
            function () use ($discardFirst) { app(AssetDraftService::class)->discard($discardFirst); return 'discarded'; },
            ['asset_draft_confirm', '-', $discardFirst->id, []],
        );
        $this->assertSame('discarded', $discardResult);
        $this->assertSame('conflict', $confirmAfterDiscard);
        $this->assertSame('discarded', $discardFirst->fresh()->status);

        $confirmFirst = $this->stage3Draft();
        [$confirmResult, $discardAfterConfirm] = $this->race(
            fn () => count(app(AssetDraftService::class)->confirm($confirmFirst)),
            ['asset_draft_discard', '-', $confirmFirst->id, []],
        );
        $this->assertSame(4, $confirmResult);
        $this->assertSame('conflict', $discardAfterConfirm);
        $this->assertSame('confirmed', $confirmFirst->fresh()->status);
    }

    public function test_mysql_stage3_r2_import_rechecks_replays_and_serializes_company_serials(): void
    {
        if (config('database.default') === 'sqlite' && config('database.connections.sqlite.database') === ':memory:'
            && ! config('database.connections.sqlite.url') && getenv('FA_R3_MYSQL_DATABASE') === false) {
            $this->markTestSkipped('Requires a provisioned disposable R3 MySQL 8.4 schema.');
        }
        FixedAssetsMysqlTestDatabase::assertIsolated();
        $company = AsabCompany::create(['name' => 'R2 Import', 'plan' => 'Professional', 'status' => 'active']);
        $brand = AsabBrand::create(['company_id' => $company->id, 'name' => 'Import R2', 'status' => 'active']);
        [$a, $b] = Branch::factory()->count(2)->create(['asab_company_id' => $company->id, 'asab_brand_id' => $brand->id])->all();
        $actor = AsabUser::create(['company_id' => $company->id, 'name' => 'Import R2 Accountant', 'email' => fake()->unique()->safeEmail(), 'password' => 'test-password', 'status' => 'active']);
        $grant = AsabUserRole::create(['user_id' => $actor->id, 'role_key' => 'accountant', 'scope' => 'all']);
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $actor->id, 'role_key' => 'accountant', 'status' => 'active']);
        $directory = storage_path('framework/testing');
        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        $paths = [];
        $upload = fn (string $path) => new UploadedFile($path, 'import.csv', 'text/csv', null, true);
        $preview = function (array $rows) use ($directory, $actor, $upload, &$paths) {
            $path = $directory.'/import-r2-'.Str::uuid().'.csv';
            $paths[] = $path;
            file_put_contents($path, "Asset Name,Category,Branch ID,Cost,Serial\n".implode("\n", $rows));
            $response = $this->actingAs($actor, 'sanctum')->post('/api/v1/accountant/assets/import/preview', ['file' => $upload($path)])->assertCreated();

            return [$response->json('batchId'), $path, array_column($response->json('rows'), 'rowId')];
        };
        $confirm = fn ($id, $path, $rows) => $this->actingAs($actor, 'sanctum')
            ->post("/api/v1/accountant/assets/import/{$id}/confirm", ['file' => $upload($path), 'selectedRowIds' => $rows]);
        $worker = fn ($id, $path, $rows) => ['asset_import_confirm', $actor->id, $id, ['file' => $path, 'rows' => $rows]];

        try {
            [$id, $path, $rows] = $preview(["Replay,kitchen,{$a->id},10,R2-A", "Other,kitchen,{$b->id},10,R2-B"]);
            [$asset, $replay] = $this->race(
                fn () => $confirm($id, $path, [$rows[0]])->assertCreated()->json('createdAssets.0.id'),
                $worker($id, $path, [$rows[0]]),
            );
            $this->assertSame('200:'.$asset, $replay);

            [$id, $path, $rows] = $preview(["Winner,kitchen,{$a->id},10,R2-C", "Conflicting,kitchen,{$b->id},10,R2-D"]);
            [, $conflict] = $this->race(fn () => $confirm($id, $path, [$rows[0]])->assertCreated(), $worker($id, $path, [$rows[1]]));
            $this->assertSame('409:IMPORT_SELECTION_CHANGED', $conflict);

            [$id, $path, $rows] = $preview(["Before revoke,kitchen,{$b->id},10,R2-E"]);
            [, $revoked] = $this->race(function () use ($confirm, $id, $path, $rows, $grant, $a) {
                $confirm($id, $path, $rows)->assertCreated();
                $grant->update(['scope' => 'branch', 'branch_ids' => [$a->id]]);
            }, $worker($id, $path, $rows));
            $this->assertSame('404:NOT_FOUND', $revoked);

            [$id1, $path1, $rows1] = $preview(["First serial,kitchen,{$a->id},10,r2-shared"]);
            [$id2, $path2, $rows2] = $preview(["Second serial,kitchen,{$a->id},20,R2-SHARED"]);
            [, $duplicate] = $this->race(fn () => $confirm($id1, $path1, $rows1)->assertCreated(), $worker($id2, $path2, $rows2));
            $this->assertSame('422:IMPORT_ROW_INVALID', $duplicate);
            $this->assertSame(1, Asset::where('company_id', $company->id)->where('serial', 'r2-shared')->count());
            $ids = Asset::where('company_id', $company->id)->pluck('id');
            $this->assertCount(4, $ids);
            $this->assertSame(4, PendingReceipt::whereIn('asab_asset_id', $ids)->count());
        } finally {
            foreach ($paths as $path) {
                @unlink($path);
            }
        }
    }

    private function stage3Draft(): AssetDraft
    {
        $company = AsabCompany::create(['name' => 'R3 Stage3 Draft Co', 'plan' => 'Professional', 'status' => 'active']);
        $brand = AsabBrand::create(['company_id' => $company->id, 'name' => 'R3 Stage3 Brand', 'sub_status' => 'active', 'status' => 'active']);
        $branches = Branch::factory()->count(2)->create(['asab_company_id' => $company->id, 'asab_brand_id' => $brand->id]);

        return AssetDraft::create([
            'draft_id' => 'R3-'.Str::upper(Str::random(10)), 'company_id' => $company->id,
            'amount' => 10001, 'asset_name' => 'R3 allocation asset', 'category' => 'kitchen',
            'useful_life_months' => 60, 'target_branches' => $branches->pluck('id')->all(),
            'custodian' => 'R3 accountant', 'qty' => 2, 'status' => 'draft',
        ]);
    }

    /** @return array{mixed, string} */
    private function race(callable $first, array $arguments, bool $rollback = false): array
    {
        $arguments[3] = base64_encode(json_encode($arguments[3], JSON_THROW_ON_ERROR));
        DB::beginTransaction();
        $process = null;
        $pipes = [];
        try {
            $firstResult = $first();
            $process = proc_open(
                [PHP_BINARY, base_path('tests/Support/fixed_assets_mysql_concurrency_worker.php'), ...$arguments],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                base_path(),
            );
            $this->assertIsResource($process);
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 10);
            $connectionLine = fgets($pipes[1]);
            $this->assertMatchesRegularExpression('/^CONNECTION_ID=\d+/', (string) $connectionLine);
            $connectionId = (int) substr(trim($connectionLine), strlen('CONNECTION_ID='));
            $this->assertNotSame((int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id, $connectionId);

            $waiting = false;
            for ($attempt = 0; $attempt < 100; $attempt++) {
                $waiting = DB::table('performance_schema.data_lock_waits as w')
                    ->join('performance_schema.threads as waiting', 'waiting.thread_id', '=', 'w.requesting_thread_id')
                    ->join('performance_schema.threads as holding', 'holding.thread_id', '=', 'w.blocking_thread_id')
                    ->where('waiting.processlist_id', $connectionId)
                    ->whereRaw('holding.processlist_id = CONNECTION_ID()')->exists();
                if ($waiting) {
                    break;
                }
                usleep(50000);
            }
            $this->assertTrue($waiting, 'Worker did not wait for the first connection in InnoDB.');
            $rollback ? DB::rollBack() : DB::commit();

            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);
            $process = null;
            $this->assertSame(0, $exitCode, (string) $stderr);
            $this->assertMatchesRegularExpression('/^RESULT=\S+/m', (string) $stdout);
            preg_match('/^RESULT=(\S+)/m', $stdout, $matches);

            return [$firstResult, $matches[1]];
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            if (is_resource($process)) {
                proc_terminate($process);
                foreach ($pipes as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
                proc_close($process);
            }
        }
    }
}
