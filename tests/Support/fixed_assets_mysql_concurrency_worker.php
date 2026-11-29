<?php

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$operation = $argv[1] ?? '';
$connectionId = Illuminate\Support\Facades\DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
fwrite(STDOUT, "CONNECTION_ID={$connectionId}\n");
fflush(STDOUT);

try {
    if ($operation === 'transfer') {
        $manager = Modules\BranchManagers\Models\BranchManager::findOrFail($argv[2]);
        app(Modules\FixedAssets\Services\TransferDisposalService::class)->create([
            'type' => 'transfer_to_branch',
            'branchId' => $argv[4],
            'assets' => [['assetId' => $argv[3], 'transferReason' => 'Concurrent duplicate regression']],
        ], $manager);
        fwrite(STDOUT, "RESULT=created\n");
        exit(0);
    }

    if ($operation === 'custody') {
        Illuminate\Support\Facades\DB::table('asab_asset_custody_transfers')->insert([
            'id' => (string) Illuminate\Support\Str::uuid(),
            'company_id' => $argv[2],
            'asset_id' => $argv[3],
            'from_employee_id' => null,
            'to_employee_id' => null,
            'from_branch_id' => $argv[4],
            'to_branch_id' => $argv[4],
            'from_name' => 'Original custodian',
            'to_name' => 'Concurrent custodian',
            'reason' => 'Concurrent idempotency regression',
            'actor_id' => $argv[5],
            'actor_type' => 'branch_manager',
            'actor_name' => 'Test actor',
            'request_key' => $argv[6],
            'transferred_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        fwrite(STDOUT, "RESULT=created\n");
        exit(0);
    }

    fwrite(STDERR, "Unknown operation.\n");
    exit(2);
} catch (Throwable $exception) {
    if ($operation === 'transfer' && (int) $exception->getCode() === 409) {
        fwrite(STDOUT, "RESULT=transfer_conflict\n");
        exit(0);
    }

    $sqlState = $exception instanceof Illuminate\Database\QueryException
        ? ($exception->errorInfo[1] ?? null)
        : null;
    if ($operation === 'custody' && (int) $sqlState === 1062) {
        fwrite(STDOUT, "RESULT=duplicate_custody_key\n");
        exit(0);
    }

    fwrite(STDERR, $exception::class.': '.$exception->getMessage()."\n");
    exit(1);
}
