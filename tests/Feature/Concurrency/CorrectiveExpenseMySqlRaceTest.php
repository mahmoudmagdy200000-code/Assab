<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use Illuminate\Support\Facades\DB;
use Modules\Custody\Models\CustodyTransaction;
use Modules\Custody\Models\PersonalLedgerTransaction;
use Modules\Custody\Services\CustodyBalanceService;
use Modules\Expense\Models\Expense;
use Modules\Expense\Models\ExpenseTimeline;
use Tests\Concerns\BuildsExpenseTenantFixtures;
use Tests\Support\FixedAssetsMysqlTestDatabase;
use Tests\TestCase;

final class CorrectiveExpenseMySqlRaceTest extends TestCase
{
    use BuildsExpenseTenantFixtures;

    public function test_mysql_owner_and_brand_manager_compete_for_one_expense_decision(): void
    {
        if (getenv('FA_R3_MYSQL_DATABASE') === false) {
            $this->markTestSkipped('Requires a disposable, UUID-pinned local MySQL schema.');
        }
        FixedAssetsMysqlTestDatabase::assertIsolated();
        $this->buildExpenseTenants();
        CustodyTransaction::create([
            'branch_manager_id' => $this->bmA1->id,
            'branch_id' => $this->branchA1->id,
            'type' => 'Cash Transfer',
            'amount' => 500,
            'is_cash_in' => true,
            'transaction_date' => now(),
        ]);
        $this->actingAs($this->bmA1, 'sanctum')->postJson('/api/branch-manager/expenses/quick-cash', [
            'expense_date' => now()->toDateString(),
            'expense_name' => 'Corrective custody race fixture',
            'total_amount' => 75,
            'payment_method' => 'custody',
            'is_draft' => false,
            'items' => [['title' => 'Synthetic item', 'amount' => 75]],
        ])->assertSuccessful();

        $expense = Expense::query()->where('branch_manager_id', $this->bmA1->id)->sole();
        $revision = (int) ($expense->review_revision ?? 1);
        $drawerBefore = PersonalLedgerTransaction::query()->count();
        $parentId = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
        $command = [
            PHP_BINARY, base_path('tests/Support/corrective_expense_mysql_worker.php'),
            (string) $this->managerA1->id, (string) $expense->id, (string) $revision,
        ];
        $stdout = tempnam(sys_get_temp_dir(), 'expense-race-out-');
        $stderr = tempnam(sys_get_temp_dir(), 'expense-race-err-');
        $this->assertIsString($stdout);
        $this->assertIsString($stderr);
        $worker = null;

        DB::beginTransaction();
        try {
            Expense::query()->whereKey($expense->id)->lockForUpdate()->firstOrFail();
            $worker = proc_open($command, [
                0 => ['pipe', 'r'],
                1 => ['file', $stdout, 'w'],
                2 => ['file', $stderr, 'w'],
            ], $pipes, base_path(), null, ['bypass_shell' => true]);
            $this->assertIsResource($worker);
            fclose($pipes[0]);
            $workerId = $this->awaitExpenseLockWait($worker, $parentId, $stdout, $stderr);
            $this->assertNotSame($parentId, $workerId);
            $this->actingAs($this->ownerA1, 'sanctum')->postJson(
                "/api/brand-owner/expenses/{$expense->id}/approve",
                ['review_revision' => $revision],
            )->assertOk();
            DB::commit();
            $deadline = microtime(true) + 20;
            do {
                $status = proc_get_status($worker);
                if (! $status['running']) {
                    break;
                }
                usleep(50000);
            } while (microtime(true) < $deadline);
            $this->assertFalse($status['running'], 'Competing decision did not finish after the lock was released.');
            $this->assertSame(0, $status['exitcode'], (string) file_get_contents($stderr));
            $this->assertMatchesRegularExpression('/^STATUS=(400|409)\r?$/m', (string) file_get_contents($stdout));
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            if (is_resource($worker)) {
                if (proc_get_status($worker)['running']) {
                    proc_terminate($worker);
                }
                proc_close($worker);
            }
            unlink($stdout);
            unlink($stderr);
        }

        $this->assertSame('approved', $expense->fresh()->status);
        $this->assertSame((string) $this->ownerA1->id, (string) $expense->fresh()->approved_by);
        $this->assertSame(1, ExpenseTimeline::query()->where('expense_id', $expense->id)
            ->whereIn('action', ['approve', 'reject'])->count());
        $movement = CustodyTransaction::query()->where('related_expense_id', $expense->id)->sole();
        $this->assertFalse((bool) $movement->is_cash_in);
        $this->assertEquals(75, $movement->amount);
        $this->assertEquals(425, app(CustodyBalanceService::class)
            ->getCustodyBalance($this->bmA1->id, $this->branchA1->id));
        $this->assertSame($drawerBefore, PersonalLedgerTransaction::query()->count());
    }

    private function awaitExpenseLockWait($worker, int $parentId, string $stdout, string $stderr): int
    {
        $deadline = microtime(true) + 25;
        do {
            $output = (string) file_get_contents($stdout);
            if (preg_match('/^CONNECTION_ID=(\d+)\r?$/m', $output, $match)) {
                $id = (int) $match[1];
                $waiting = DB::table('performance_schema.data_lock_waits as w')
                    ->join('performance_schema.threads as requesting', 'requesting.THREAD_ID', '=', 'w.REQUESTING_THREAD_ID')
                    ->join('performance_schema.threads as blocking', 'blocking.THREAD_ID', '=', 'w.BLOCKING_THREAD_ID')
                    ->where('requesting.PROCESSLIST_ID', $id)
                    ->where('blocking.PROCESSLIST_ID', $parentId)
                    ->exists();
                if ($waiting) {
                    return $id;
                }
            }
            if (! proc_get_status($worker)['running']) {
                $this->fail('Competing request exited before waiting for the expense lock: '.$output.file_get_contents($stderr));
            }
            usleep(50000);
        } while (microtime(true) < $deadline);

        $this->fail('MySQL did not report the competing request waiting for the expense lock.');
    }
}
