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
use Modules\BranchManagers\Models\BranchManager;
use Modules\Inventory\Models\InventoryStockMovement;
use Modules\Purchase\Enums\OrderItemStatus;
use Modules\Purchase\Enums\OrderStatus;
use Modules\Purchase\Enums\OrderType;
use Modules\Purchase\Models\BranchItem;
use Modules\Purchase\Models\GoodsReceipt;
use Modules\Purchase\Models\Item;
use Modules\Purchase\Models\PurchaseInvoice;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Models\PurchaseOrderItem;
use Modules\Supplier\Models\Supplier;
use Tests\TestCase;

/**
 * R16/Wave1 partial-receipt tolerance race, isolated to one disposable local MySQL 8.4.3 schema.
 * Opt-in only with PURCHASE_CORRECTIVE_MYSQL_TESTS=1; never accepts MySQL at a remote host.
 */
class CorrectivePurchaseMySqlConcurrencyTest extends TestCase
{
    private array $workers = [];
    private array $tempPaths = [];
    private ?string $companyId = null;
    private ?string $branchId = null;
    private ?string $orderId = null;
    private array $userIds = [];
    private ?BranchManager $mobileManager = null;
    private ?AsabUser $branchActor = null;
    private ?AsabUser $ownerActor = null;
    private ?string $branchToken = null;
    private ?string $ownerToken = null;
    private ?string $mobileToken = null;
    private ?Supplier $supplier = null;
    private ?Item $item = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('PURCHASE_CORRECTIVE_MYSQL_TESTS') !== '1') {
            $this->markTestSkipped('NOT_RUN: corrective partial-price race requires an isolated disposable MySQL 8.4.3 schema.');
        }
        $db = DB::connection();
        $schema = (string) $db->getDatabaseName();
        $host = (string) $db->getConfig('host');
        $port = (string) $db->getConfig('port');
        if ($db->getDriverName() !== 'mysql'
            || ! in_array($host, ['127.0.0.1', 'localhost'], true)
            || $port !== (string) getenv('PURCHASE_CORRECTIVE_MYSQL_PORT')
            || preg_match('/^assab_corrective_purchase_[a-z0-9]+$/', $schema) !== 1
            || $schema !== (string) getenv('PURCHASE_CORRECTIVE_MYSQL_DATABASE')) {
            throw new \LogicException("SAFETY GUARD BLOCKED: refusing corrective purchase race target '{$host}:{$port}/{$schema}'.");
        }
        $meta = $db->getPdo()->query('SELECT CONNECTION_ID() AS cid, DATABASE() AS db_name, USER() AS db_user, VERSION() AS version, @@default_storage_engine AS engine, @@transaction_isolation AS iso')->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame($schema, (string) ($meta['db_name'] ?? ''));
        $this->assertMatchesRegularExpression('/^8\.4\.3(?:\b|$)/', (string) ($meta['version'] ?? ''));
        $this->assertStringNotContainsStringIgnoringCase('MariaDB', (string) ($meta['version'] ?? ''));
        $this->assertSame('InnoDB', (string) ($meta['engine'] ?? ''));
        $this->assertSame('REPEATABLE-READ', strtoupper((string) ($meta['iso'] ?? '')));
        $tables = ['purchase_orders', 'purchase_order_items', 'goods_receipts', 'goods_receipt_items', 'purchase_invoices', 'inventory_stock_movements'];
        $marks = implode(',', array_fill(0, count($tables), '?'));
        $engines = DB::select("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN ({$marks})", array_merge([$schema], $tables));
        $engineMap = [];
        foreach ($engines as $row) {
            $engineMap[(string) ($row->TABLE_NAME ?? $row->table_name)] = (string) ($row->ENGINE ?? $row->engine);
        }
        foreach ($tables as $table) {
            $this->assertSame('InnoDB', $engineMap[$table] ?? null, "{$table} must be InnoDB in the isolated schema.");
        }

        $tag = bin2hex(random_bytes(5));
        $company = AsabCompany::create(['name' => 'Corrective purchase '.$tag, 'plan' => 'Professional', 'status' => 'active']);
        $this->companyId = $company->id;
        $brand = AsabBrand::create(['company_id' => $company->id, 'name' => 'Corrective brand '.$tag, 'sub_status' => 'active', 'status' => 'active']);
        $branch = Branch::factory()->create(['name' => 'Corrective branch '.$tag, 'asab_company_id' => $company->id, 'asab_brand_id' => $brand->id]);
        $this->branchId = $branch->id;
        $this->mobileManager = BranchManager::factory()->create(['branch_id' => $branch->id, 'is_active' => true, 'status' => 'active']);
        $this->supplier = Supplier::create(['name' => 'Corrective supplier '.$tag, 'email' => "corrective-{$tag}@test.local", 'password' => 'secret123', 'is_active' => true]);
        $this->item = Item::create(['name' => 'Corrective item '.$tag, 'unit' => 'kg', 'is_active' => true]);
        BranchItem::create(['branch_id' => $branch->id, 'item_id' => $this->item->id, 'price' => 300.00, 'quantity' => 0]);

        $this->branchActor = $this->makeDecisionActor($company->id, $branch, 'branch-manager', $tag);
        $this->ownerActor = $this->makeDecisionActor($company->id, $branch, 'brand-owner', $tag);
        $this->branchToken = $this->branchActor->createToken('corrective-purchase-branch-worker')->plainTextToken;
        $this->ownerToken = $this->ownerActor->createToken('corrective-purchase-owner-worker')->plainTextToken;
        $this->mobileToken = $this->mobileManager->createToken('corrective-purchase-mobile-worker')->plainTextToken;
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as [$worker, $stdout, $stderr, $signal]) {
            if (is_resource($worker)) {
                if (proc_get_status($worker)['running']) {
                    proc_terminate($worker);
                }
                proc_close($worker);
            }
            @unlink($stdout);
            @unlink($stderr);
        }
        foreach ($this->tempPaths as $path) {
            if (is_dir($path)) {
                foreach (glob($path.'/*') ?: [] as $file) {
                    @unlink($file);
                }
                @rmdir($path);
            } elseif (is_file($path)) {
                @unlink($path);
            }
        }
        try {
            if ($this->orderId) {
                $receiptIds = DB::table('goods_receipts')->where('purchase_order_id', $this->orderId)->pluck('id')->all();
                if ($receiptIds !== []) {
                    $operationIds = DB::table('asab_operations')->whereIn('source_id', $receiptIds)->pluck('id')->all();
                    if ($operationIds !== []) {
                        DB::table('asab_approval_steps')->whereIn('operation_id', $operationIds)->delete();
                        DB::table('asab_operations')->whereIn('id', $operationIds)->delete();
                    }
                    DB::table('purchase_variances')->whereIn('goods_receipt_id', $receiptIds)->delete();
                    DB::table('purchase_invoices')->whereIn('goods_receipt_id', $receiptIds)->delete();
                    DB::table('inventory_stock_movements')->where('source_type', 'goods_receipt')->whereIn('source_id', $receiptIds)->delete();
                    DB::table('goods_receipt_items')->whereIn('goods_receipt_id', $receiptIds)->delete();
                    DB::table('goods_receipts')->whereIn('id', $receiptIds)->delete();
                }
                DB::table('order_timelines')->where('purchase_order_id', $this->orderId)->delete();
                DB::table('purchase_order_items')->where('purchase_order_id', $this->orderId)->delete();
                DB::table('purchase_orders')->where('id', $this->orderId)->delete();
            }
            if ($this->branchId) {
                DB::table('inventory_monthly_costs')->where('branch_id', $this->branchId)->delete();
                DB::table('branch_inventory')->where('branch_id', $this->branchId)->delete();
                DB::table('branch_item')->where('branch_id', $this->branchId)->delete();
            }
            if ($this->userIds !== []) {
                DB::table('personal_access_tokens')->where('tokenable_type', AsabUser::class)->whereIn('tokenable_id', $this->userIds)->delete();
                DB::table('asab_company_users')->whereIn('user_id', $this->userIds)->delete();
                DB::table('asab_user_roles')->whereIn('user_id', $this->userIds)->delete();
                DB::table('asab_users')->whereIn('id', $this->userIds)->delete();
            }
            if ($this->mobileManager) {
                DB::table('personal_access_tokens')->where('tokenable_type', BranchManager::class)->where('tokenable_id', $this->mobileManager->id)->delete();
                DB::table('branch_managers')->where('id', $this->mobileManager->id)->delete();
            }
            if ($this->supplier) {
                DB::table('suppliers')->where('id', $this->supplier->id)->delete();
            }
            if ($this->item) {
                DB::table('items')->where('id', $this->item->id)->delete();
            }
            if ($this->branchId) {
                DB::table('branches')->where('id', $this->branchId)->delete();
            }
            if ($this->companyId) {
                DB::table('asab_brands')->where('company_id', $this->companyId)->delete();
                DB::table('asab_companies')->where('id', $this->companyId)->delete();
            }
        } catch (\Throwable) {
            // The disposable schema is discarded by the owning runner after test teardown.
        }
        parent::tearDown();
    }

    public function test_mysql_serializes_partial_receipt_price_approvals_at_cumulative_cap(): void
    {
        $subtotal = 3000.00;
        $order = PurchaseOrder::create([
            'order_number' => 'PO-CORR-'.strtoupper(Str::random(8)), 'order_type' => OrderType::VIA_PURCHASING_OFFICER,
            'status' => OrderStatus::CONFIRMED, 'branch_id' => $this->branchId, 'requested_by' => $this->mobileManager->id,
            'sourceable_type' => Supplier::class, 'sourceable_id' => $this->supplier->id, 'supplier_id' => $this->supplier->id,
            'subtotal' => $subtotal, 'tax_rate' => 0, 'tax_amount' => 0, 'total_amount' => $subtotal,
        ]);
        $this->orderId = $order->id;
        $line = PurchaseOrderItem::create([
            'purchase_order_id' => $order->id, 'item_id' => $this->item->id, 'item_name' => $this->item->name,
            'quantity_ordered' => 10, 'quantity_confirmed' => 10, 'unit_price' => 300, 'total_price' => 3000,
            'unit_of_measurement' => 'kg', 'status' => OrderItemStatus::CONFIRMED,
        ]);
        $this->receive($order, $line, 5);
        $receipts = GoodsReceipt::where('purchase_order_id', $order->id)->orderBy('created_at')->orderBy('id')->get();
        $this->assertCount(1, $receipts);
        $first = $receipts[0];
        $firstLine = $first->items()->firstOrFail();
        $this->invoice($first, $line, $firstLine, '311.00', 'CORR-FIRST-'.$order->id);

        $firstUrl = "/api/v1/purchase/receiving/{$first->id}/decisions/price";
        $firstReview = $this->actingAs($this->branchActor, 'sanctum')->getJson($firstUrl)->assertOk()->json();
        $this->assertSame(5500, $firstReview['lines'][0]['assessment']['variance_halalas']);
        $this->assertSame(['branch-manager'], $firstReview['lines'][0]['assessment']['required_roles']);

        $barriers = $this->makeBarrierDir();
        $parentConnection = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
        DB::beginTransaction();
        $workerTwo = null;
        try {
            $firstApproval = $this->actingAs($this->branchActor, 'sanctum')->postJson($firstUrl.'/approve', [
                'context_hash' => $firstReview['context_hash'], 'receipt_item_ids' => [$firstLine->id],
                'reason' => 'Concurrent cumulative price review',
            ])->assertOk();
            $firstOperation = \Modules\Admin\Models\Operation::withoutGlobalScopes()->findOrFail($firstApproval->json('id'));
        $workerTwo = $this->spawnWorker([
            'signal' => $barriers.'/w2',
            'steps' => [
                [
                    'uri' => "/api/v1/purchase/receiving/orders/{$order->id}/start", 'method' => 'POST', 'token' => $this->mobileToken,
                    'capture_receipt_order_id' => $order->id,
                    'payload' => ['items' => [['item_id' => $line->id, 'quantity_received' => 5, 'quality' => 'normal']], 'document_type' => 'delivery_note'],
                ],
                [
                    'uri' => '/api/v1/purchase/receiving/{receipt:0}/invoice', 'method' => 'POST', 'token' => $this->mobileToken,
                    'receipt_from_step' => 0,
                    'idempotency_key' => (string) Str::uuid(),
                    'payload' => [
                        'invoice_number' => 'CORR-SECOND-'.$order->id, 'invoice_date' => today()->toDateString(),
                        'invoice_lines' => [['purchase_order_item_id' => $line->id, 'unit_price' => '311.00']], 'tax_rate' => 0,
                    ],
                ],
                ['uri' => '/api/v1/purchase/receiving/{receipt:0}/decisions/price', 'method' => 'GET', 'token' => $this->branchToken, 'receipt_from_step' => 0],
                [
                    'uri' => '/api/v1/purchase/receiving/{receipt:0}/decisions/price/approve', 'method' => 'POST', 'token' => $this->branchToken,
                    'receipt_from_step' => 0, 'payload_from_review_step' => 2, 'receipt_item_from_step' => 0,
                    'payload' => ['reason' => 'Branch manager must not exceed cumulative cap'],
                ],
                [
                    'uri' => '/api/v1/purchase/receiving/{receipt:0}/decisions/price/approve', 'method' => 'POST', 'token' => $this->ownerToken,
                    'receipt_from_step' => 0, 'payload_from_review_step' => 2, 'receipt_item_from_step' => 0,
                    'payload' => ['reason' => 'Scoped owner approves cumulative excess'],
                ],
            ],
        ]);
        $this->awaitFile($barriers.'/w2.started', 75, $workerTwo);
        $this->awaitPurchaseOrderLockWait($workerTwo, $order->id, $parentConnection);
        DB::commit();
        } catch (\Throwable $error) {
            if (DB::transactionLevel() > 0) DB::rollBack();
            throw $error;
        }
        $firstOperationId = (string) $firstOperation->id;
        $secondResult = $this->decodeWorker($workerTwo);
        $this->assertNotSame($parentConnection, $secondResult['connection_id']);
        $this->assertSame(201, $secondResult['responses'][0]['http_status']);
        $this->assertSame(201, $secondResult['responses'][1]['http_status']);
        $this->assertSame(200, $secondResult['responses'][2]['http_status']);
        $this->assertSame(11000, $secondResult['responses'][2]['body']['lines'][0]['assessment']['variance_halalas']);
        $this->assertSame(['brand-owner', 'brand-manager'], $secondResult['responses'][2]['body']['lines'][0]['assessment']['required_roles']);
        $this->assertSame(403, $secondResult['responses'][3]['http_status']);
        $this->assertSame(200, $secondResult['responses'][4]['http_status']);

        $secondOperationId = (string) ($secondResult['responses'][4]['body']['id'] ?? '');
        $secondReceiptId = (string) ($secondResult['responses'][0]['captured']['receipt_id'] ?? '');
        $this->assertNotSame('', $firstOperationId);
        $this->assertNotSame('', $secondOperationId);
        $this->assertNotSame('', $secondReceiptId);
        $this->assertSame(2, DB::table('asab_operations')->whereIn('id', [$firstOperationId, $secondOperationId])
            ->where('status', 'approved')->count());
        $this->assertSame($this->ownerActor->id, (string) DB::table('asab_operations')->where('id', $secondOperationId)->value('approved_by_id'));
        $this->assertSame(2, GoodsReceipt::where('purchase_order_id', $order->id)->count());
        $this->assertSame(10.0, (float) $line->fresh()->quantity_received);
        $this->assertSame(311000, (int) InventoryStockMovement::where('source_type', 'goods_receipt')
            ->whereIn('source_id', [$first->id, $secondReceiptId])->sum('total_cost_halalas'));
    }

    private function makeDecisionActor(string $companyId, Branch $branch, string $role, string $tag): AsabUser
    {
        $actor = AsabUser::create([
            'company_id' => $companyId, 'branch_id' => $branch->id, 'name' => $role.' '.$tag,
            'email' => $role.'-'.$tag.'@corrective.test', 'password' => 'secret123', 'status' => 'active',
        ]);
        $assignment = $role === 'branch-manager'
            ? ['scope' => 'branch', 'branch_ids' => [$branch->id]]
            : ['scope' => 'brand', 'brand_ids' => [$branch->asab_brand_id]];
        AsabUserRole::create(['user_id' => $actor->id, 'role_key' => $role] + $assignment);
        CompanyUser::create(['user_id' => $actor->id, 'company_id' => $companyId, 'role_key' => $role, 'status' => 'active']);
        $this->userIds[] = $actor->id;
        return $actor;
    }

    private function receive(PurchaseOrder $order, PurchaseOrderItem $line, float $quantity): GoodsReceipt
    {
        $this->actingAs($this->mobileManager, 'sanctum')->postJson("/api/v1/purchase/receiving/orders/{$order->id}/start", [
            'items' => [['item_id' => $line->id, 'quantity_received' => $quantity, 'quality' => 'normal']], 'document_type' => 'delivery_note',
        ])->assertCreated();
        return GoodsReceipt::where('purchase_order_id', $order->id)->latest('created_at')->firstOrFail();
    }

    private function invoice(GoodsReceipt $receipt, PurchaseOrderItem $source, object $receiptLine, string $price, string $number): void
    {
        $this->actingAs($this->mobileManager, 'sanctum')->postJson("/api/v1/purchase/receiving/{$receipt->id}/invoice", [
            'invoice_number' => $number, 'invoice_date' => today()->toDateString(),
            'invoice_lines' => [['purchase_order_item_id' => $source->id, 'unit_price' => $price]], 'tax_rate' => 0,
        ])->assertCreated();
    }

    private function makeBarrierDir(): string
    {
        $dir = sys_get_temp_dir().'/corrective_purchase_race_'.Str::uuid();
        mkdir($dir, 0700, true);
        $this->tempPaths[] = $dir;
        return $dir;
    }

    private function spawnWorker(array $input): array
    {
        $stdout = tempnam(sys_get_temp_dir(), 'purchase-race-out-');
        $stderr = tempnam(sys_get_temp_dir(), 'purchase-race-err-');
        $this->assertIsString($stdout);
        $this->assertIsString($stderr);
        $workerIni = getenv('PHPRC');
        if (! is_string($workerIni) || $workerIni === '' || ! is_file($workerIni)) {
            throw new \LogicException('SAFETY GUARD BLOCKED: isolated absolute worker PHP INI is unavailable.');
        }
        $worker = proc_open([
            PHP_BINARY, '-c', $workerIni, base_path('tests/Support/CorrectivePurchaseMySqlConcurrencyWorker.php'),
            json_encode($input, JSON_THROW_ON_ERROR),
        ], [0 => ['pipe', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']],
            $pipes, base_path(), null, ['bypass_shell' => true]);
        $this->assertIsResource($worker);
        fclose($pipes[0]);
        $info = [$worker, $stdout, $stderr, (string) $input['signal']];
        $this->workers[] = $info;
        return $info;
    }

    private function awaitFile(string $path, int $timeoutSeconds = 20, array ...$watch): void
    {
        $deadline = microtime(true) + $timeoutSeconds;
        while (! is_file($path)) {
            foreach ($watch as [$worker, $stdout, $stderr]) {
                if (! proc_get_status($worker)['running']) {
                    $this->fail('Worker exited before barrier '.$path.': '.file_get_contents($stderr).file_get_contents($stdout));
                }
            }
            if (microtime(true) >= $deadline) {
                $details = '';
                foreach ($watch as [, $stdout, $stderr]) {
                    $details .= (string) @file_get_contents($stdout).(string) @file_get_contents($stderr);
                }
                $this->fail('Timed out waiting for worker barrier '.$path.': '.$details);
            }
            usleep(10000);
        }
    }

    private function awaitPurchaseOrderLockWait(array $workerInfo, string $orderId, int $blockingConnection): void
    {
        [$worker, $stdout, $stderr, $signal] = $workerInfo;
        $deadline = microtime(true) + 20;
        do {
            $connectedPath = $signal.'.connected';
            if (is_file($connectedPath)) {
                $connected = json_decode((string) file_get_contents($connectedPath), true);
                $connection = (int) ($connected['connection_id'] ?? 0);
                $waiting = DB::table('performance_schema.data_lock_waits as w')
                    ->join('performance_schema.threads as requesting', 'requesting.THREAD_ID', '=', 'w.REQUESTING_THREAD_ID')
                    ->join('performance_schema.threads as blocking', 'blocking.THREAD_ID', '=', 'w.BLOCKING_THREAD_ID')
                    ->join('performance_schema.data_locks as lock', function ($join) {
                        $join->on('lock.ENGINE', '=', 'w.ENGINE')->on('lock.ENGINE_LOCK_ID', '=', 'w.REQUESTING_ENGINE_LOCK_ID');
                    })
                    ->where('requesting.PROCESSLIST_ID', $connection)->where('blocking.PROCESSLIST_ID', $blockingConnection)
                    ->where('lock.OBJECT_SCHEMA', DB::connection()->getDatabaseName())->where('lock.OBJECT_NAME', 'purchase_orders')->exists();
                if ($waiting) return;
            }
            if (! proc_get_status($worker)['running'] || microtime(true) >= $deadline) {
                $this->fail("No performance_schema lock wait observed for purchase_orders row {$orderId}; worker output: ".(string) file_get_contents($stdout).(string) file_get_contents($stderr));
            }
            usleep(10000);
        } while (true);
    }

    private function decodeWorker(array $workerInfo): array
    {
        [$worker, $stdout, $stderr, $signal] = $workerInfo;
        $deadline = microtime(true) + 30;
        do {
            $status = proc_get_status($worker);
            if (! $status['running']) break;
            if (microtime(true) >= $deadline) {
                proc_terminate($worker);
                $this->fail('Corrective purchase worker timed out: '.file_get_contents($stderr).file_get_contents($stdout));
            }
            usleep(50000);
        } while (true);
        $exitCode = $status['exitcode'];
        proc_close($worker);
        foreach ($this->workers as $index => $started) {
            if ($started[0] === $worker) {
                unset($this->workers[$index]);
                break;
            }
        }
        $output = (string) file_get_contents($stdout);
        $error = (string) file_get_contents($stderr);
        @unlink($stdout);
        @unlink($stderr);
        $this->assertSame(0, $exitCode, 'Corrective purchase worker failed: '.$error.$output);
        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame((string) DB::connection()->getDatabaseName(), $result['database']);
        $this->assertMatchesRegularExpression('/^8\.4\.3(?:\b|$)/', $result['version']);
        $this->assertSame('InnoDB', $result['engine']);
        $this->assertSame('REPEATABLE-READ', strtoupper($result['isolation']));
        return $result;
    }
}
