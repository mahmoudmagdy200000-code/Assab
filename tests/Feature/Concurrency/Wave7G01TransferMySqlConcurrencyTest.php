<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyUser;
use Modules\Branch\Models\Branch;
use Modules\Inventory\Models\InternalTransferVariance;
use Modules\Inventory\Models\InventoryStockMovement;
use Modules\Purchase\Enums\OrderStatus;
use Modules\Purchase\Enums\OrderType;
use Modules\Purchase\Models\BranchInventory;
use Modules\Purchase\Models\BranchItem;
use Modules\Purchase\Models\GoodsReceipt;
use Modules\Purchase\Models\GoodsReceiptItem;
use Modules\Purchase\Models\Item;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Models\PurchaseOrderItem;
use Modules\Purchase\Services\PurchaseOrderService;
use Tests\TestCase;

/**
 * G01/G02 Wave 7: two independent PHP workers race the same transfer receipt
 * against an isolated native MySQL instance. SQLite is deliberately rejected.
 */
class Wave7G01TransferMySqlConcurrencyTest extends TestCase
{
    private array $workers = [];
    private array $temporaryPaths = [];
    private array $workerExitCodes = [];
    private ?string $orderId = null;
    private ?string $companyId = null;
    private ?string $branchFromId = null;
    private ?string $branchToId = null;
    private array $itemIds = [];
    private array $expectedQuantities = [];
    private ?string $actorId = null;
    private ?string $token = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertIsolatedMySql();
        $this->createFixture();
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as [$process, $stdout, $stderr]) {
            if (is_resource($process)) {
                if (proc_get_status($process)['running']) {
                    proc_terminate($process);
                }
                proc_close($process);
            }
            @unlink($stdout);
            @unlink($stderr);
        }

        foreach ($this->temporaryPaths as $path) {
            if (is_dir($path)) {
                foreach (glob($path.'/*') ?: [] as $file) {
                    @unlink($file);
                }
                @rmdir($path);
            } elseif (is_file($path)) {
                @unlink($path);
            }
        }

        // This runner owns a disposable schema. Delete the exact synthetic
        // records if possible; the runner drops the whole server regardless.
        try {
            if ($this->orderId) {
                $receiptIds = DB::table('goods_receipts')->where('purchase_order_id', $this->orderId)->pluck('id')->all();
                if ($receiptIds !== []) {
                    $operationIds = DB::table('asab_operations')->where('source_type', GoodsReceipt::class)
                        ->whereIn('source_id', $receiptIds)->pluck('id')->all();
                    if ($operationIds !== []) {
                        DB::table('asab_approval_steps')->whereIn('operation_id', $operationIds)->delete();
                        DB::table('asab_operations')->whereIn('id', $operationIds)->delete();
                    }
                    DB::table('inventory_stock_movements')->whereIn('source_id', $receiptIds)->delete();
                    DB::table('goods_receipt_items')->whereIn('goods_receipt_id', $receiptIds)->delete();
                    DB::table('goods_receipts')->whereIn('id', $receiptIds)->delete();
                }
                DB::table('inventory_stock_movements')->where('source_type', 'purchase_order')->where('source_id', $this->orderId)->delete();
                DB::table('internal_transfer_variances')->where('purchase_order_id', $this->orderId)->delete();
                DB::table('purchase_order_items')->where('purchase_order_id', $this->orderId)->delete();
                DB::table('purchase_orders')->where('id', $this->orderId)->delete();
            }
            if ($this->branchFromId || $this->branchToId) {
                $branches = array_values(array_filter([$this->branchFromId, $this->branchToId]));
                DB::table('branch_inventory')->whereIn('branch_id', $branches)->delete();
                DB::table('branch_item')->whereIn('branch_id', $branches)->delete();
                DB::table('internal_transfer_variances')->whereIn('from_branch_id', $branches)->orWhereIn('to_branch_id', $branches)->delete();
            }
            if ($this->actorId) {
                DB::table('personal_access_tokens')->where('tokenable_type', AsabUser::class)->where('tokenable_id', $this->actorId)->delete();
                DB::table('asab_company_users')->where('user_id', $this->actorId)->delete();
                DB::table('asab_user_roles')->where('user_id', $this->actorId)->delete();
                DB::table('asab_users')->where('id', $this->actorId)->delete();
            }
            if ($this->branchFromId || $this->branchToId) {
                DB::table('branches')->whereIn('id', array_values(array_filter([$this->branchFromId, $this->branchToId])))->delete();
            }
            if ($this->companyId) {
                DB::table('asab_brands')->where('company_id', $this->companyId)->delete();
                DB::table('asab_companies')->where('id', $this->companyId)->delete();
            }
            if ($this->itemIds !== []) {
                DB::table('items')->whereIn('id', $this->itemIds)->delete();
            }
        } catch (\Throwable) {
            // Disposable isolated schema is destroyed by the owning runner.
        }

        parent::tearDown();
    }

    public function test_mysql_serializes_concurrent_same_key_transfer_receipts_without_duplicate_stock_or_cost(): void
    {
        $order = PurchaseOrder::findOrFail($this->orderId);
        $lines = PurchaseOrderItem::where('purchase_order_id', $order->id)->orderBy('id')->get();
        $this->assertCount(2, $lines);

        $key = 'wave7-g01-'.Str::uuid();
        $payload = [
            'items' => $lines->map(fn (PurchaseOrderItem $line): array => [
                'purchase_order_item_id' => $line->id,
                'quantity_received' => $this->expectedQuantities[(string) $line->item_id],
            ])->all(),
            'idempotency_key' => $key,
        ];
        $barrier = sys_get_temp_dir().'/wave7_g01_mysql_'.Str::uuid();
        mkdir($barrier, 0700, true);
        $this->temporaryPaths[] = $barrier;
        $firstRelease = $barrier.'/release-a';
        $secondRelease = $barrier.'/release-b';

        $parentConnection = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
        DB::beginTransaction();
        try {
            // Hold an isolated parent-connection row lock to keep the first
            // request in flight long enough for the same-key retry to arrive.
            // This test does not claim that a worker lock wait was observed.
            DB::table('purchase_orders')->where('id', $order->id)->lockForUpdate()->first();
            $parentHasOrderLock = DB::table('performance_schema.data_locks as lock')
                ->join('performance_schema.threads as owner', 'owner.THREAD_ID', '=', 'lock.THREAD_ID')
                ->where('owner.PROCESSLIST_ID', $parentConnection)
                ->where('lock.OBJECT_SCHEMA', DB::connection()->getDatabaseName())
                ->where('lock.OBJECT_NAME', 'purchase_orders')
                ->where('lock.LOCK_STATUS', 'GRANTED')->exists();
            $this->assertTrue($parentHasOrderLock, 'The parent connection must hold a granted InnoDB order-row lock before workers start.');
            $first = $this->spawnWorker($barrier.'/a', $firstRelease, $order->id, $payload);
            $this->awaitFile($barrier.'/a.ready', $first);
            file_put_contents($firstRelease, json_encode(['release_epoch' => microtime(true)], JSON_THROW_ON_ERROR));
            $this->awaitFile($barrier.'/a.started', $first);
            $firstReady = json_decode((string) file_get_contents($first['signal'].'.ready'), true);
            $firstConnection = (int) ($firstReady['connection_id'] ?? 0);
            $inFlightLockWait = $this->awaitWorkerOrderLockWait($firstConnection, $parentConnection, $order->id, $first);

            // Do not start the duplicate until MySQL proves the winner has
            // reserved this key and is blocked inside the command. This makes
            // the required 409-in-flight outcome deterministic and observable.
            $second = $this->spawnWorker($barrier.'/b', $secondRelease, $order->id, $payload);
            $this->awaitFile($barrier.'/b.ready', $second);
            file_put_contents($secondRelease, json_encode(['release_epoch' => microtime(true)], JSON_THROW_ON_ERROR));
            $this->awaitFile($barrier.'/b.started', $second);
            $responseB = $this->finishWorker($second);
            $this->assertSame(409, $responseB['http_status'], 'A duplicate sent while the winner is observably in flight must return 409, never a second 201.');
            $this->assertSame('IDEMPOTENCY_IN_PROGRESS', $responseB['body']['code'] ?? null);
            $firstState = proc_get_status($first['worker']);
            $this->assertTrue($firstState['running'], 'The winning request must still be blocked when the duplicate reports IDEMPOTENCY_IN_PROGRESS.');
            $this->writeConcurrentObservation($order->id, $parentConnection, [$firstConnection, (int) json_decode((string) file_get_contents($second['signal'].'.ready'), true)['connection_id']], [
                ['connection_id' => $firstConnection, 'running' => true, 'started' => (string) file_get_contents($first['signal'].'.started')],
                ['connection_id' => (int) json_decode((string) file_get_contents($second['signal'].'.ready'), true)['connection_id'], 'running' => false, 'response' => $responseB],
            ], $inFlightLockWait, $responseB);
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::commit();
            }
        }

        $responseA = $this->finishWorker($first);
        $responses = [$responseA, $responseB];
        $statuses = array_column($responses, 'http_status');
        sort($statuses);
        $this->assertSame([201, 409], $statuses, 'The observed in-flight duplicate must fail closed with IDEMPOTENCY_IN_PROGRESS while the winner succeeds once.');
        $inProgressResponses = array_values(array_filter($responses, static fn (array $response): bool => $response['http_status'] === 409));
        $successfulResponses = array_values(array_filter($responses, static fn (array $response): bool => $response['http_status'] === 201));
        $this->assertCount(1, $inProgressResponses);
        $this->assertSame('IDEMPOTENCY_IN_PROGRESS', $inProgressResponses[0]['body']['code'] ?? null);
        $this->assertNotEmpty($successfulResponses);
        $receiptId = $successfulResponses[0]['body']['data']['id'] ?? null;
        $this->assertIsString($receiptId);
        foreach ($successfulResponses as $successfulResponse) {
            $this->assertSame($receiptId, $successfulResponse['body']['data']['id'] ?? null);
        }

        // Retry the identical request after the first transaction completes;
        // this is the response-loss recovery contract and must return the same receipt.
        $replayRelease = $barrier.'/release-replay';
        $replay = $this->spawnWorker($barrier.'/replay', $replayRelease, $order->id, $payload);
        $this->awaitFile($barrier.'/replay.ready', $replay);
        file_put_contents($replayRelease, json_encode(['release_epoch' => microtime(true)], JSON_THROW_ON_ERROR));
        $this->awaitFile($barrier.'/replay.started', $replay);
        $replayResponse = $this->finishWorker($replay);
        $this->assertSame(201, $replayResponse['http_status'], json_encode($replayResponse));
        $this->assertSame($receiptId, $replayResponse['body']['data']['id'] ?? null);

        $expectedKey = hash('sha256', $order->id."\0".$key);
        $receipts = GoodsReceipt::where('purchase_order_id', $order->id)->get();
        $this->assertCount(1, $receipts);
        $this->assertSame($expectedKey, $receipts->sole()->internal_transfer_idempotency_key);
        $this->assertSame(2, GoodsReceiptItem::where('goods_receipt_id', $receiptId)->count());

        $inMovements = InventoryStockMovement::where('movement_type', 'transfer_in')
            ->where('source_type', 'goods_receipt')->where('source_id', $receiptId)->orderBy('item_id')->get();
        $this->assertCount(2, $inMovements);
        $expectedMovements = [];
        foreach ($this->expectedQuantities as $itemId => $quantity) {
            $expectedMovements[$itemId] = ['quantity' => (float) $quantity, 'cost_halalas' => $quantity * 1500];
        }
        foreach ($inMovements as $movement) {
            $expected = $expectedMovements[(string) $movement->item_id] ?? null;
            $this->assertIsArray($expected);
            $this->assertEquals($expected['quantity'], (float) $movement->qty_delta);
            $this->assertSame($expected['cost_halalas'], (int) $movement->total_cost_halalas);
        }
        $this->assertSame(2, InventoryStockMovement::where('movement_type', 'transfer_in')
            ->whereIn('source_id', $receipts->modelKeys())->count());

        $outMovements = InventoryStockMovement::where('movement_type', 'transfer_out')
            ->where('source_type', 'purchase_order')->where('source_id', $order->id)->get();
        $this->assertCount(2, $outMovements);
        foreach ($outMovements as $movement) {
            $quantity = (float) ($this->expectedQuantities[(string) $movement->item_id] ?? -1);
            $this->assertGreaterThan(0, $quantity);
            $this->assertEquals(-$quantity, (float) $movement->qty_delta);
            $this->assertSame((int) ($quantity * 1500), (int) $movement->total_cost_halalas);
        }
        $this->assertSame(
            (int) array_sum(array_map(fn ($quantity) => $quantity * 1500, $this->expectedQuantities)),
            (int) $inMovements->sum('total_cost_halalas'),
            'The received movement cost must equal the source dispatch cost exactly once.'
        );

        $finalOrder = $order->fresh();
        $this->assertSame(OrderStatus::CLOSED, $finalOrder->status);
        $variances = InternalTransferVariance::where('purchase_order_id', $order->id)->orderBy('item_id')->get();
        $this->assertCount(2, $variances);
        foreach ($variances as $variance) {
            $quantity = (float) ($this->expectedQuantities[(string) $variance->item_id] ?? -1);
            $this->assertGreaterThan(0, $quantity);
            $this->assertSame('CLOSED', $variance->status);
            $this->assertEquals(0.0, (float) $variance->in_transit_qty);
            $this->assertEquals($quantity, (float) $variance->received_qty);
        }

        foreach ($this->expectedQuantities as $itemId => $quantity) {
            $destinationStock = (float) BranchInventory::where('branch_id', $this->branchToId)->where('item_id', $itemId)->value('available_quantity');
            $sourceStock = (float) BranchInventory::where('branch_id', $this->branchFromId)->where('item_id', $itemId)->value('available_quantity');
            $this->assertEquals((float) $quantity, $destinationStock, 'Receiver balance must include the receipt quantity once.');
            $this->assertEquals(50.0 - (float) $quantity, $sourceStock, 'Sender balance must reflect one dispatch only.');
        }

        $connectionIds = array_map(static function (array $worker): int {
            $ready = json_decode((string) file_get_contents($worker['signal'].'.ready'), true);
            return (int) ($ready['connection_id'] ?? 0);
        }, [$first, $second, $replay]);
        $this->assertCount(3, array_unique($connectionIds), 'Concurrent workers and response-loss replay must use independent MySQL connections.');
        $this->assertGreaterThan(
            $responseA['request_started_at_epoch'],
            $responseB['request_started_at_epoch'],
            'The duplicate request must start after the winning request.'
        );
        $this->assertLessThan(
            $responseA['request_finished_at_epoch'],
            $responseB['request_started_at_epoch'],
            'The duplicate request must start before the winning request finishes.'
        );
        $this->assertLessThan(
            $responseA['request_finished_at_epoch'],
            $responseB['request_finished_at_epoch'],
            'The in-flight duplicate response must finish before the winning request finishes.'
        );
        $this->writeConcurrencyResult($order, $key, [$first, $second, $replay], [$responseA, $responseB, $replayResponse], $receipts, $inMovements, $outMovements);
    }

    private function assertIsolatedMySql(): void
    {
        if (getenv('G01_WAVE7_MYSQL_TESTS') !== '1') {
            $this->markTestSkipped('NOT_RUN: requires the Wave 7 disposable MySQL runner.');
        }

        $connection = DB::connection();
        $schema = (string) $connection->getDatabaseName();
        $host = (string) $connection->getConfig('host');
        $port = (string) $connection->getConfig('port');
        if ($connection->getDriverName() !== 'mysql'
            || $host !== '127.0.0.1'
            || $port !== (string) getenv('G01_WAVE7_MYSQL_PORT')
            || preg_match('/^assab_wave7_g01_[a-z0-9]+$/', $schema) !== 1
            || $schema !== (string) getenv('G01_WAVE7_MYSQL_DATABASE')) {
            throw new \LogicException("SAFETY GUARD BLOCKED: refusing transfer concurrency target '{$host}:{$port}/{$schema}'.");
        }

        $meta = $connection->getPdo()->query('SELECT CONNECTION_ID() AS cid, DATABASE() AS db_name, VERSION() AS version, @@server_uuid AS server_uuid, @@default_storage_engine AS engine, @@transaction_isolation AS iso')->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame($schema, (string) ($meta['db_name'] ?? ''));
        $this->assertMatchesRegularExpression('/^8\.4\.3(?:\b|$)/', (string) ($meta['version'] ?? ''));
        $this->assertStringNotContainsStringIgnoringCase('MariaDB', (string) ($meta['version'] ?? ''));
        $this->assertSame((string) getenv('G01_WAVE7_MYSQL_SERVER_UUID'), (string) ($meta['server_uuid'] ?? ''));
        $this->assertSame('InnoDB', (string) ($meta['engine'] ?? ''));
        $this->assertSame('REPEATABLE-READ', strtoupper((string) ($meta['iso'] ?? '')));
        $this->assertStringStartsWith('assab_wave7_g01_', $schema);

        $tables = ['purchase_orders', 'purchase_order_items', 'goods_receipts', 'goods_receipt_items', 'internal_transfer_variances', 'branch_inventory', 'inventory_stock_movements'];
        $marks = implode(',', array_fill(0, count($tables), '?'));
        $rows = DB::select("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN ({$marks})", array_merge([$schema], $tables));
        $engines = [];
        foreach ($rows as $row) {
            $engines[(string) ($row->TABLE_NAME ?? $row->table_name)] = (string) ($row->ENGINE ?? $row->engine);
        }
        foreach ($tables as $table) {
            $this->assertSame('InnoDB', $engines[$table] ?? null, "{$table} must be InnoDB for row-lock evidence.");
        }
    }

    private function createFixture(): void
    {
        $tag = bin2hex(random_bytes(5));
        $company = AsabCompany::create(['name' => 'Wave7 G01 '.$tag, 'plan' => 'Professional', 'status' => 'active']);
        $this->companyId = (string) $company->id;
        $brand = AsabBrand::create(['company_id' => $company->id, 'name' => 'Wave7 brand '.$tag, 'sub_status' => 'active', 'status' => 'active']);
        $source = Branch::factory()->create(['name' => 'W7-SRC-'.$tag, 'asab_company_id' => $company->id, 'asab_brand_id' => $brand->id]);
        $destination = Branch::factory()->create(['name' => 'W7-DST-'.$tag, 'asab_company_id' => $company->id, 'asab_brand_id' => $brand->id]);
        $this->branchFromId = (string) $source->id;
        $this->branchToId = (string) $destination->id;

        $receiver = AsabUser::create([
            'company_id' => $company->id, 'branch_id' => $destination->id,
            'name' => 'Wave7 receiver '.$tag, 'email' => 'wave7-receiver-'.$tag.'@test.local',
            'password' => 'synthetic-test-password', 'status' => 'active',
        ]);
        $this->actorId = (string) $receiver->id;
        AsabUserRole::create([
            'user_id' => $receiver->id, 'role_key' => 'branch-manager', 'scope' => 'branch',
            'branch_ids' => [$destination->id],
        ]);
        CompanyUser::create(['company_id' => $company->id, 'user_id' => $receiver->id, 'role_key' => 'branch-manager', 'status' => 'active']);
        $this->token = $receiver->createToken('wave7-g01-mysql')->plainTextToken;

        $items = [];
        foreach ([['Wave7 flour '.$tag, 3], ['Wave7 cups '.$tag, 2]] as [$name, $quantity]) {
            $item = Item::create(['name' => $name, 'unit_of_measurement' => 'piece']);
            $this->itemIds[] = (string) $item->id;
            $this->expectedQuantities[(string) $item->id] = (int) $quantity;
            BranchItem::create(['branch_id' => $source->id, 'item_id' => $item->id, 'quantity' => 50, 'unit_price' => 15]);
            BranchInventory::create(['branch_id' => $source->id, 'item_id' => $item->id, 'available_quantity' => 50]);
            BranchItem::create(['branch_id' => $destination->id, 'item_id' => $item->id, 'quantity' => 0, 'unit_price' => 15]);
            BranchInventory::create(['branch_id' => $destination->id, 'item_id' => $item->id, 'available_quantity' => 0]);
            $items[] = [$item, $quantity];
        }

        $order = PurchaseOrder::create([
            'order_number' => 'IT-W7-'.$tag, 'order_type' => OrderType::INTERNAL_TRANSFER,
            'branch_id' => $destination->id, 'to_branch_id' => $destination->id,
            'from_branch_id' => $source->id, 'sourceable_type' => Branch::class, 'sourceable_id' => $source->id,
            'requested_by' => $receiver->id, 'status' => OrderStatus::FULLY_APPROVED,
            'subtotal' => 75, 'tax_rate' => 0, 'tax_amount' => 0, 'total_amount' => 75,
        ]);
        $this->orderId = (string) $order->id;
        foreach ($items as [$item, $quantity]) {
            PurchaseOrderItem::create([
                'purchase_order_id' => $order->id, 'item_id' => $item->id, 'item_name' => $item->name,
                'quantity_ordered' => $quantity, 'quantity_confirmed' => $quantity,
                'unit_price' => 15, 'total_price' => $quantity * 15,
                'unit_of_measurement' => 'piece', 'status' => 'confirmed',
            ]);
        }

        app(PurchaseOrderService::class)->dispatchInternalTransferStock($order->fresh(['items', 'branch']), (string) $receiver->id);
    }

    private function spawnWorker(string $signal, string $release, string $orderId, array $payload): array
    {
        $stdout = tempnam(sys_get_temp_dir(), 'wave7-g01-out-');
        $stderr = tempnam(sys_get_temp_dir(), 'wave7-g01-err-');
        $this->assertIsString($stdout);
        $this->assertIsString($stderr);
        $workerIni = getenv('PHPRC');
        if (! is_string($workerIni) || $workerIni === '' || ! is_file($workerIni)) {
            throw new \LogicException('SAFETY GUARD BLOCKED: isolated worker PHP INI is unavailable.');
        }
        $input = [
            'signal' => $signal, 'release' => $release, 'order_id' => $orderId,
            'token' => $this->token, 'payload' => $payload,
        ];
        $worker = proc_open([
            PHP_BINARY, '-c', $workerIni, base_path('tests/Support/Wave7G01TransferMysqlWorker.php'),
            json_encode($input, JSON_THROW_ON_ERROR),
        ], [0 => ['pipe', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']],
            $pipes, base_path(), null, ['bypass_shell' => true]);
        $this->assertIsResource($worker);
        fclose($pipes[0]);
        $info = compact('worker', 'stdout', 'stderr', 'signal');
        $this->workers[] = [$worker, $stdout, $stderr];
        return $info;
    }

    private function awaitFile(string $path, array $worker, int $timeoutSeconds = 20): void
    {
        $deadline = microtime(true) + $timeoutSeconds;
        while (! is_file($path)) {
            if (! proc_get_status($worker['worker'])['running']) {
                $this->fail('Worker exited before barrier '.$path.': '.(string) file_get_contents($worker['stderr']).(string) file_get_contents($worker['stdout']));
            }
            if (microtime(true) >= $deadline) {
                $this->fail('Timed out waiting for worker barrier '.$path.': '.(string) file_get_contents($worker['stderr']).(string) file_get_contents($worker['stdout']));
            }
            usleep(10000);
        }
    }

    private function awaitWorkerOrderLockWait(int $workerConnection, int $parentConnection, string $orderId, array $worker): array
    {
        $deadline = microtime(true) + 20;
        do {
            $rows = DB::select(
                'SELECT waiting.PROCESSLIST_ID AS waiting_connection_id,
                        blocking.PROCESSLIST_ID AS blocking_connection_id,
                        requested.OBJECT_SCHEMA AS object_schema,
                        requested.OBJECT_NAME AS object_name,
                        requested.INDEX_NAME AS index_name,
                        requested.LOCK_TYPE AS lock_type,
                        requested.LOCK_MODE AS lock_mode,
                        requested.LOCK_STATUS AS lock_status,
                        requested.LOCK_DATA AS lock_data
                   FROM performance_schema.data_lock_waits AS waits
                   JOIN performance_schema.threads AS waiting
                     ON waiting.THREAD_ID = waits.REQUESTING_THREAD_ID
                   JOIN performance_schema.threads AS blocking
                     ON blocking.THREAD_ID = waits.BLOCKING_THREAD_ID
                   JOIN performance_schema.data_locks AS requested
                     ON requested.ENGINE = waits.ENGINE
                    AND requested.ENGINE_LOCK_ID = waits.REQUESTING_ENGINE_LOCK_ID
                  WHERE waiting.PROCESSLIST_ID = ?
                    AND blocking.PROCESSLIST_ID = ?
                    AND requested.OBJECT_NAME = ?',
                [$workerConnection, $parentConnection, 'purchase_orders']
            );
            if ($rows !== []) {
                $observation = [
                    'order_id' => $orderId,
                    'observed_at_epoch' => microtime(true),
                    'waiting_connection_id' => $workerConnection,
                    'blocking_connection_id' => $parentConnection,
                    'proof' => (array) $rows[0],
                ];
                $directory = getenv('ASSAB_WAVE7_G01_EVIDENCE_DIR');
                if (is_string($directory) && $directory !== '' && is_dir($directory)) {
                    file_put_contents($directory.'/g01-inflight-lock-wait.json', json_encode($observation, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
                }
                return $observation;
            }
            if (! proc_get_status($worker['worker'])['running']) {
                $this->fail('Winner exited before an InnoDB order-row wait was observed.');
            }
            if (microtime(true) >= $deadline) {
                $this->fail('Timed out waiting for MySQL to show the winner blocked on its purchase_orders row.');
            }
            usleep(10000);
        } while (true);
    }

    private function writeConcurrentObservation(string $orderId, int $parentConnection, array $workerConnections, array $workerStates, array $lockWait, array $duplicateResponse): void
    {
        $directory = getenv('ASSAB_WAVE7_G01_EVIDENCE_DIR');
        if (! is_string($directory) || $directory === '' || ! is_dir($directory)) {
            return;
        }
        file_put_contents($directory.'/g01-concurrent-observation.json', json_encode([
            'order_id' => $orderId,
            'parent_connection_id' => $parentConnection,
            'worker_connection_ids' => $workerConnections,
            'worker_states' => $workerStates,
            'in_flight_lock_wait' => $lockWait,
            'duplicate_response_while_winner_blocked' => $duplicateResponse,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    }

    private function writeConcurrencyResult(PurchaseOrder $order, string $key, array $workers, array $responses, $receipts, $inMovements, $outMovements): void
    {
        $directory = getenv('ASSAB_WAVE7_G01_EVIDENCE_DIR');
        if (! is_string($directory) || $directory === '' || ! is_dir($directory)) {
            return;
        }
        $connections = [];
        foreach ($workers as $worker) {
            $connections[] = json_decode((string) file_get_contents($worker['signal'].'.ready'), true);
        }
        file_put_contents($directory.'/g01-concurrency-result.json', json_encode([
            'order_id' => $order->id,
            'same_idempotency_key_sha256' => hash('sha256', $order->id."\0".$key),
            'worker_connections' => $connections,
            'worker_responses' => $responses,
            'receipt_count_for_order' => $receipts->count(),
            'receipt_ids' => $receipts->modelKeys(),
            'transfer_in_count' => $inMovements->count(),
            'transfer_out_count' => $outMovements->count(),
            'destination_stock_by_item' => BranchInventory::where('branch_id', $this->branchToId)->pluck('available_quantity', 'item_id')->all(),
            'source_stock_by_item' => BranchInventory::where('branch_id', $this->branchFromId)->pluck('available_quantity', 'item_id')->all(),
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    }

    private function finishWorker(array $worker): array
    {
        $process = $worker['worker'];
        $deadline = microtime(true) + 30;
        $status = null;
        do {
            $status = proc_get_status($process);
            if (! $status['running']) {
                $this->workerExitCodes[$worker['signal']] = (int) $status['exitcode'];
                break;
            }
            if (microtime(true) >= $deadline) {
                proc_terminate($process);
                $this->fail('Transfer worker timed out: '.(string) file_get_contents($worker['stderr']));
            }
            usleep(10000);
        } while (true);
        $exitCode = $this->workerExitCodes[$worker['signal']] ?? (int) ($status['exitcode'] ?? -1);
        $exit = proc_close($process);
        if ($exitCode === -1 && $exit !== -1) {
            $exitCode = $exit;
        }
        $stdout = (string) file_get_contents($worker['stdout']);
        $stderr = (string) file_get_contents($worker['stderr']);
        $this->assertSame(0, $exitCode, 'Worker failure (proc_close='.$exit.'): '.$stderr.' '.$stdout);
        $decoded = json_decode($stdout, true);
        $this->assertIsArray($decoded, 'Worker output must be JSON: '.$stdout.' '.$stderr);
        $this->assertFileExists($worker['signal'].'.ready');
        return $decoded;
    }
}
