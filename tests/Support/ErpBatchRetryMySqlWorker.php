<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Admin\Models\ErpBatch;
use Modules\Admin\Services\ErpBatchService;
use Modules\Admin\Services\RealtimeBroadcaster;

$input = json_decode($argv[1] ?? '', true, 512, JSON_THROW_ON_ERROR);
$r17Directory = (string) ($input['barrier'] ?? '');
$r17WorkerName = (string) ($input['name'] ?? 'unknown');
$r17Trace = static function (string $stage) use ($r17Directory, $r17WorkerName): void {
    if ($r17Directory !== '' && is_dir($r17Directory)) {
        file_put_contents($r17Directory.'/'.$r17WorkerName.'.stages.log', gmdate('c').' '.$stage.PHP_EOL, FILE_APPEND | LOCK_EX);
    }
};
$r17Trace('process-start');
$r17Root = dirname(__DIR__, 2);
$r17ConfiguredAutoload = getenv('R17_WAVE7_AUTOLOAD');
$r17AutoloadCandidates = [];
if (is_string($r17ConfiguredAutoload) && $r17ConfiguredAutoload !== '') {
    $r17AutoloadCandidates[] = $r17ConfiguredAutoload;
}
$r17AutoloadCandidates[] = $r17Root.'/vendor/autoload.php';
$r17AutoloadCandidates[] = $r17Root.'/vendor-r02/autoload.php'; // local R02 overlay fallback only
$r17AutoloadPath = null;
foreach ($r17AutoloadCandidates as $candidate) {
    if (is_file($candidate)) {
        $r17AutoloadPath = realpath($candidate);
        break;
    }
}
if (! is_string($r17AutoloadPath)) {
    throw new RuntimeException('R17 worker could not find an autoloader; set R17_WAVE7_AUTOLOAD or provide vendor/autoload.php.');
}
require $r17AutoloadPath;
$r17Trace('autoload-loaded');
$r17LocalOverlay = realpath($r17Root.'/vendor-r02/autoload.php');
if (is_string($r17LocalOverlay) && $r17AutoloadPath === $r17LocalOverlay) {
    // Only the R02 local overlay can retain stale Composer module mappings.
    // Load the candidate service directly in that isolated harness; ordinary
    // repository/CI runs use their normal vendor/autoload.php mapping.
    require_once $r17Root.'/Modules/Admin/app/Services/ErpBatchService.php';
    $r17Trace('r02-service-loaded');
} else {
    $r17Trace('repository-service-autoloaded');
}

final class R17ProbeBroadcaster extends RealtimeBroadcaster
{
    public function erpBatchCompleted(ErpBatch $batch): void
    {
        $path = (string) getenv('R17_WAVE7_EVIDENCE_DIR').DIRECTORY_SEPARATOR.'barrier-'.getenv('R17_WAVE7_RUN_ID').DIRECTORY_SEPARATOR.'completion-events.jsonl';
        file_put_contents($path, json_encode(['batch_id' => $batch->batch_id, 'status' => $batch->status], JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX);
    }
}

final class R17ProbeErpBatchService extends ErpBatchService
{
    protected function postToConnector(ErpBatch $batch): array
    {
        $name = (string) getenv('R17_WAVE7_WORKER_NAME');
        $directory = (string) getenv('R17_WAVE7_EVIDENCE_DIR').DIRECTORY_SEPARATOR.'barrier-'.getenv('R17_WAVE7_RUN_ID');
        $path = $directory.'/connector-calls.jsonl';
        $connection = DB::connection();
        $connectionId = (int) $connection->getPdo()->query('SELECT CONNECTION_ID()')->fetchColumn();
        file_put_contents($path, json_encode([
            'worker' => $name, 'batch_id' => $batch->batch_id,
            'connection_id' => $connectionId, 'transaction_level' => $connection->transactionLevel(),
            'model_status' => $batch->status,
        ], JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX);
        file_put_contents($directory.'/'.$name.'.connector-entered', 'entered');
        if ($name === 'first') {
            $release = $directory.'/release-first-connector';
            $deadline = microtime(true) + 90;
            while (! is_file($release)) {
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('R17 synthetic connector timed out waiting for release.');
                }
                usleep(10000);
            }
        }

        return ['ok' => true, 'mock' => true, 'r17SyntheticConnector' => true];
    }
}

try {
    $r17Trace('before-app-bootstrap');
    $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
    $r17Trace('bootstrap-app-file-returned');
    $consoleKernel = $app->make(\Illuminate\Contracts\Console\Kernel::class);
    $r17Trace('console-kernel-resolved');
    $bootstrappers = (new ReflectionProperty($consoleKernel, 'bootstrappers'))->getValue($consoleKernel);
    foreach ($bootstrappers as $bootstrapper) {
        $r17Trace('bootstrapper-start:'.$bootstrapper);
        $app->bootstrapWith([$bootstrapper]);
        if ($bootstrapper === \Illuminate\Foundation\Bootstrap\LoadConfiguration::class) {
            $compiled = (string) getenv('R17_VIEW_COMPILED_PATH');
            if ($compiled !== '' && is_dir($compiled)) {
                $app['config']->set('view.compiled', $compiled);
                $app['config']->set('view.paths', [resource_path('views')]);
                $r17Trace('test-view-cache-configured');
            } else {
                $r17Trace('test-view-cache-path-missing');
            }
        }
        $r17Trace('bootstrapper-done:'.$bootstrapper);
    }
    $app->loadDeferredProviders();
    $r17Trace('deferred-providers-loaded');
    $r17Trace('application-bootstrapped-with-console-kernel-list');

    if (getenv('R17_BOOTSTRAP_ONLY') === '1') {
        echo json_encode(['bootstrap' => 'PASS', 'base_path' => base_path(), 'database' => 'NOT_OPENED', 'http' => 'NOT_SENT'], JSON_THROW_ON_ERROR);
        exit(0);
    }

    foreach (['name', 'role', 'token', 'key', 'batch_id', 'run_id'] as $field) {
        if (! is_string($input[$field] ?? null) || $input[$field] === '') {
            throw new InvalidArgumentException('R17 worker input missing '.$field);
        }
    }
    $name = $input['name'];
    $role = $input['role'];
    putenv('R17_WAVE7_RUN_ID='.$input['run_id']);
    putenv('R17_WAVE7_WORKER_NAME='.$name);
    $directory = (string) getenv('R17_WAVE7_EVIDENCE_DIR').DIRECTORY_SEPARATOR.'barrier-'.$input['run_id'];
    $connection = DB::connection();
    $r17Trace('database-connection-resolved');
    $meta = $connection->getPdo()->query('SELECT CONNECTION_ID() AS cid, DATABASE() AS db_name, VERSION() AS version, @@server_uuid AS server_uuid, @@default_storage_engine AS engine, @@transaction_isolation AS iso')->fetch(PDO::FETCH_ASSOC);
    $schema = (string) $connection->getDatabaseName();
    if (getenv('R17_WAVE7_MYSQL_TESTS') !== '1'
        || $connection->getDriverName() !== 'mysql'
        || (string) $connection->getConfig('host') !== '127.0.0.1'
        || (string) $connection->getConfig('port') !== (string) getenv('R17_WAVE7_MYSQL_PORT')
        || $schema !== (string) getenv('R17_WAVE7_MYSQL_DATABASE')
        || preg_match('/^assab_wave7_r17_[a-z0-9]+$/', $schema) !== 1
        || $schema !== (string) ($meta['db_name'] ?? '')
        || preg_match('/^8\.4\.3(?:\b|$)/', (string) ($meta['version'] ?? '')) !== 1
        || (string) ($meta['server_uuid'] ?? '') !== (string) getenv('R17_WAVE7_MYSQL_SERVER_UUID')
        || strcasecmp((string) ($meta['engine'] ?? ''), 'InnoDB') !== 0
        || strtoupper((string) ($meta['iso'] ?? '')) !== 'REPEATABLE-READ') {
        fwrite(STDERR, 'SAFETY GUARD BLOCKED: refusing ERP retry worker database target.'.PHP_EOL);
        exit(70);
    }
    $servicePath = realpath((string) (new ReflectionClass(ErpBatchService::class))->getFileName());
    if ($servicePath !== realpath(dirname(__DIR__, 2).'/Modules/Admin/app/Services/ErpBatchService.php')) {
        fwrite(STDERR, 'SAFETY GUARD BLOCKED: ERP worker loaded service code outside the R02 candidate.'.PHP_EOL);
        exit(75);
    }

    $app->instance(RealtimeBroadcaster::class, new R17ProbeBroadcaster());
    $app->instance(ErpBatchService::class, $app->make(R17ProbeErpBatchService::class));
    file_put_contents($directory.'/'.$name.'.ready', json_encode([
        'connection_id' => (int) $meta['cid'], 'schema' => $schema,
        'server_uuid' => (string) $meta['server_uuid'], 'version' => (string) $meta['version'],
        'role' => $role,
    ], JSON_THROW_ON_ERROR));

    $mode = (string) ($input['mode'] ?? 'retry');
    $payload = match ($mode) {
        'admin_export' => ['batchIds' => [$input['batch_id']]],
        'head_create_export' => ['operationIds' => [$input['operation_id']]],
        default => [],
    };
    $path = match ($mode) {
        'admin_export' => '/api/v1/admin/erp/export',
        'head_create_export' => '/api/v1/erp/batches',
        default => '/api/v1/erp/batches/'.rawurlencode($input['batch_id']).'/retry',
    };
    $request = Request::create(
        $path,
        'POST', $payload, [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$input['token'],
            'HTTP_IDEMPOTENCY_KEY' => $input['key'],
        ], json_encode($payload, JSON_THROW_ON_ERROR)
    );
    $started = microtime(true);
    $kernel = $app->make(Kernel::class);
    file_put_contents($directory.'/'.$name.'.request-started', json_encode(['at_epoch' => microtime(true), 'path' => $path], JSON_THROW_ON_ERROR));
    $response = $kernel->handle($request);
    $body = json_decode((string) $response->getContent(), true) ?? ['raw' => $response->getContent()];
    $kernel->terminate($request, $response);
    echo json_encode([
        'worker' => $name, 'mode' => $mode, 'path' => $path, 'role' => $role, 'connection_id' => (int) $meta['cid'],
        'service_path' => $servicePath, 'service_sha256' => hash_file('sha256', (string) $servicePath),
        'idempotency_key_sha256' => hash('sha256', $input['key']),
        'http_status' => $response->getStatusCode(), 'body' => $body,
        'request_started_at_epoch' => $started, 'request_finished_at_epoch' => microtime(true),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error).': '.$error->getMessage().PHP_EOL.$error->getTraceAsString().PHP_EOL);
    exit(74);
}
