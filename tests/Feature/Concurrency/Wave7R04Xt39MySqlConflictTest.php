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
use Modules\Admin\Models\Operation;
use Modules\Branch\Models\Branch;
use Tests\TestCase;

/**
 * R04 / G16 XT-39: Real MySQL 8.4.3 concurrent conflicting decisions test.
 * Two independent PHP processes with separate MySQL connections race to
 * final-approve vs reject the same accountant-approved operation.
 */
final class Wave7R04Xt39MySqlConflictTest extends TestCase
{
    private array $workers = [];

    protected function tearDown(): void
    {
        foreach ($this->workers as $w) {
            if (is_resource($w['process'])) {
                if (proc_get_status($w['process'])['running']) {
                    proc_terminate($w['process']);
                }
                proc_close($w['process']);
            }
        }
        parent::tearDown();
    }

    public function test_mysql_concurrent_conflicting_final_approve_and_reject_serialize_with_single_winner(): void
    {
        if (getenv('R17_WAVE7_MYSQL_TESTS') !== '1' || DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires isolated MySQL harness (R17_WAVE7_MYSQL_TESTS=1).');
        }

        $company = AsabCompany::create(['name' => 'XT39 MySQL Co', 'plan' => 'Professional', 'status' => 'active']);
        $brand = AsabBrand::create(['company_id' => $company->id, 'name' => 'XT39 MySQL Brand', 'status' => 'active']);
        $branch = Branch::factory()->create(['asab_brand_id' => $brand->id, 'asab_company_id' => $company->id]);

        $headA = $this->makeHead($company->id, 'xt39-head-a');
        $headB = $this->makeHead($company->id, 'xt39-head-b');
        $tokenA = $headA->createToken('xt39-a')->plainTextToken;
        $tokenB = $headB->createToken('xt39-b')->plainTextToken;

        $op = Operation::create([
            'public_id' => 'XT39-'.strtoupper(Str::random(8)),
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'module_key' => 'waste',
            'amount' => 4200,
            'match' => 'exact',
            'status' => Operation::STATUS_APPROVED,
            'erp_posted' => false,
            'operation_date' => '2026-12-14 12:00:00',
        ]);

        $evidenceDir = (string) getenv('R17_WAVE7_EVIDENCE_DIR');
        $this->assertNotSame('', $evidenceDir);
        $barrier = $evidenceDir.DIRECTORY_SEPARATOR.'xt39-barrier-'.Str::uuid();
        mkdir($barrier, 0700, true);

        $wA = $this->spawnWorker('approve_worker', 'final_approve', $op->id, $tokenA, $barrier);
        $wB = $this->spawnWorker('reject_worker', 'reject', $op->id, $tokenB, $barrier);

        $this->awaitFile($barrier.'/approve_worker.ready', $wA, 30);
        $this->awaitFile($barrier.'/reject_worker.ready', $wB, 30);

        file_put_contents($barrier.'/go', '1');

        $this->awaitFile($barrier.'/approve_worker.result.json', $wA, 30);
        $this->awaitFile($barrier.'/reject_worker.result.json', $wB, 30);

        $resA = json_decode((string) file_get_contents($barrier.'/approve_worker.result.json'), true, 512, JSON_THROW_ON_ERROR);
        $resB = json_decode((string) file_get_contents($barrier.'/reject_worker.result.json'), true, 512, JSON_THROW_ON_ERROR);

        $this->assertNotSame($resA['connection_id'], $resB['connection_id'], 'Workers must use distinct MySQL connections.');

        $statuses = [$resA['status'], $resB['status']];
        sort($statuses);
        $this->assertSame([200, 409], $statuses, 'Exactly one conflicting decision must succeed (200) and the other fail closed (409).');

        $fresh = $op->fresh();
        if ($resA['status'] === 200) {
            $this->assertSame(Operation::STATUS_FINAL, $fresh->status);
        } else {
            // Head rejecting an accountant-approved operation returns it to pending/rejected per workflow
            $this->assertNotSame(Operation::STATUS_FINAL, $fresh->status);
            $this->actingAs($headA, 'sanctum')
                ->postJson('/api/v1/erp/batches', ['operationIds' => [$fresh->id]])
                ->assertStatus(422);
            $this->assertFalse((bool) $fresh->fresh()->erp_posted);
        }
    }

    private function makeHead(string $companyId, string $prefix): AsabUser
    {
        $user = AsabUser::create([
            'company_id' => $companyId,
            'name' => $prefix,
            'email' => $prefix.'-'.Str::uuid().'@erp.test',
            'password' => 'synthetic-test-password',
            'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $user->id, 'role_key' => 'head', 'scope' => 'all', 'branch_ids' => []]);
        CompanyUser::create(['user_id' => $user->id, 'company_id' => $companyId, 'role_key' => 'head', 'status' => 'active']);

        return $user;
    }

    private function spawnWorker(string $name, string $action, string $opId, string $token, string $barrier): array
    {
        $workerScript = base_path('tests/Support/Wave7R04Xt39ConflictWorker.php');
        $payload = base64_encode(json_encode([
            'name' => $name,
            'action' => $action,
            'operation_id' => $opId,
            'token' => $token,
            'barrier' => $barrier,
        ], JSON_THROW_ON_ERROR));

        $cmd = escapeshellarg(PHP_BINARY).' '.escapeshellarg($workerScript).' '.$payload;
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($cmd, $descriptors, $pipes, base_path());
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $entry = ['process' => $proc, 'pipes' => $pipes];
        $this->workers[] = $entry;

        return $entry;
    }

    private function awaitFile(string $path, array $worker, int $timeoutSeconds): void
    {
        $deadline = microtime(true) + $timeoutSeconds;
        while (! is_file($path)) {
            if (microtime(true) >= $deadline) {
                $err = stream_get_contents($worker['pipes'][2]);
                $this->fail("Timed out waiting for {$path}. Worker stderr: {$err}");
            }
            usleep(10000);
        }
    }
}
