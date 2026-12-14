<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Admin\Models\ApprovalStep;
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
 * Wave 8 XT-36 (G24 + G07):
 * Combined branch-filter preview + exact batch membership + concurrent/idempotent replay test
 * for ErpBatchService / HeadController / HeadCompanyController.
 */
class Wave8Xt36BranchFilterReplayTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $company;

    private Branch $branchA;

    private Branch $branchB;

    private AsabUser $accountant;

    private AsabUser $headA;

    private AsabUser $headB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = AsabCompany::create([
            'name' => 'Wave 8 XT36 Co',
            'plan' => 'Professional',
            'status' => 'active',
        ]);
        $brand = AsabBrand::create([
            'company_id' => $this->company->id,
            'name' => 'Wave 8 XT36 Brand',
            'sub_status' => 'active',
            'status' => 'active',
        ]);
        $this->branchA = Branch::factory()->create([
            'name' => 'XT36 Branch A',
            'asab_brand_id' => $brand->id,
            'asab_company_id' => $this->company->id,
        ]);
        $this->branchB = Branch::factory()->create([
            'name' => 'XT36 Branch B',
            'asab_brand_id' => $brand->id,
            'asab_company_id' => $this->company->id,
        ]);

        $this->accountant = $this->makeUser('xt36-acc', 'accountant');
        $this->headA = $this->makeUser('xt36-head-a', 'head');
        $this->headB = $this->makeUser('xt36-head-b', 'head');
    }

    public function test_xt36_branch_filtered_preview_cannot_silently_widen_and_concurrent_replay_is_idempotent(): void
    {
        $day = '2026-12-14 12:00:00';
        $opA1 = $this->makePendingOp($this->branchA, 'waste', 10000, $day, 'XT36-A1');
        $opA2 = $this->makePendingOp($this->branchA, 'waste', 15000, $day, 'XT36-A2');
        $opB1 = $this->makePendingOp($this->branchB, 'waste', 20000, $day, 'XT36-B1');

        // Drive all 3 operations through Accountant approve -> Head final-approve,
        // which seeds ONE shared ready ErpBatch for (company × sales × 2026-12-14).
        foreach ([$opA1, $opA2, $opB1] as $op) {
            $appRes = $this->actingAs($this->accountant, 'sanctum')
                ->postJson('/api/v1/company/me/operations/'.$op->id.'/approve');
            $this->assertSame(200, $appRes->getStatusCode(), (string) $appRes->getContent());

            $finalRes = $this->actingAs($this->headA, 'sanctum')
                ->postJson('/api/v1/company/me/operations/'.$op->id.'/final-approve', [], [
                    'Idempotency-Key' => 'xt36-final-'.$op->id,
                ]);
            $this->assertSame(200, $finalRes->getStatusCode(), (string) $finalRes->getContent());
        }

        $this->assertSame(1, ErpBatch::count());
        $readyBatch = ErpBatch::firstOrFail();
        $this->assertSame('ready', $readyBatch->status);
        $this->assertSame(3, (int) $readyBatch->operation_count);
        $this->assertSame(45000, (int) $readyBatch->total_amount);

        // 1. G24: Branch-filtered preview returns ONLY Branch A's operation IDs
        $previewA = $this->actingAs($this->headA, 'sanctum')
            ->getJson('/api/v1/company/me/erp/preview?moduleKey=waste&branchId='.$this->branchA->id)
            ->assertOk()
            ->json();

        $previewIds = collect($previewA['data'])->pluck('id')->sort()->values()->all();
        $expectedBranchAIds = collect([$opA1->id, $opA2->id])->sort()->values()->all();
        $this->assertSame($expectedBranchAIds, $previewIds);
        $this->assertSame(2, (int) $previewA['meta']['count']);
        $this->assertSame(25000, (int) $previewA['meta']['totalAmountHalalas']);

        // 2. G24: Confirming only the branch-filtered subset against a multi-branch ready batch
        // MUST fail closed with 409 BATCH_SELECTION_MISMATCH and zero side effects.
        $this->actingAs($this->headA, 'sanctum')
            ->postJson('/api/v1/erp/batches', ['operationIds' => $previewIds], ['Idempotency-Key' => 'xt36-partial-subset'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'BATCH_SELECTION_MISMATCH');

        $this->assertSame('ready', $readyBatch->fresh()->status);
        $this->assertSame(0, Operation::where('erp_posted', true)->count());
        $this->assertSame(0, ApprovalStep::where('stage_id', 'erp')->count());

        // 3. G07 + Replay: Exporting the complete batch membership succeeds once
        $allIds = [$opA1->id, $opA2->id, $opB1->id];
        $replayHeaders = ['Idempotency-Key' => 'xt36-full-export-key'];

        $firstExport = $this->actingAs($this->headA, 'sanctum')
            ->postJson('/api/v1/erp/batches', ['operationIds' => $allIds], $replayHeaders)
            ->assertCreated()
            ->json();

        // Same Idempotency-Key replay (e.g. response drop) returns identical batch without re-posting
        $sameKeyReplay = $this->actingAs($this->headA, 'sanctum')
            ->postJson('/api/v1/erp/batches', ['operationIds' => $allIds], $replayHeaders)
            ->assertCreated()
            ->json();

        $this->assertSame($firstExport['batches'][0]['batchId'], $sameKeyReplay['batches'][0]['batchId']);
        $this->assertSame('exported', $firstExport['batches'][0]['status']);
        $this->assertSame(3, (int) $firstExport['batches'][0]['operationCount']);
        $this->assertSame(45000, (int) $firstExport['batches'][0]['totalAmountHalalas']);

        // Competing head caller with a different Idempotency-Key & stale operationIds fails closed (422)
        $this->actingAs($this->headB, 'sanctum')
            ->postJson('/api/v1/erp/batches', ['operationIds' => $allIds], ['Idempotency-Key' => 'xt36-competing-head-key'])
            ->assertStatus(422);

        // Verify no duplicate batches, no duplicate ERP approval steps, and all 3 ops posted once
        $this->assertSame(1, ErpBatch::count());
        $this->assertSame(3, Operation::where('erp_posted', true)->count());
        $this->assertSame(3, ApprovalStep::where('stage_id', 'erp')->count());
    }

    public function test_xt36_partial_failure_retries_only_failed_batch_without_duplicating_exported_batch(): void
    {
        $day = '2026-12-14 12:00:00';
        $sale = $this->makePendingOp($this->branchA, 'waste', 11500, $day, 'XT36-WASTE-OK');
        $expense = $this->makePendingOp($this->branchB, 'inventory', 2500, $day, 'XT36-INV-FAIL');

        foreach ([$sale, $expense] as $op) {
            $appRes = $this->actingAs($this->accountant, 'sanctum')
                ->postJson('/api/v1/company/me/operations/'.$op->id.'/approve');
            $this->assertSame(200, $appRes->getStatusCode(), (string) $appRes->getContent());
            $this->actingAs($this->headA, 'sanctum')
                ->postJson('/api/v1/company/me/operations/'.$op->id.'/final-approve', [], ['Idempotency-Key' => 'xt36-p2-'.$op->id])
                ->assertOk();
        }

        // Force connector failure on inventory only, waste succeeds
        config()->set('asab.erp.force_fail', ['inventory']);

        $exportRes = $this->actingAs($this->headA, 'sanctum')
            ->postJson('/api/v1/erp/batches', ['operationIds' => [$sale->id, $expense->id]], ['Idempotency-Key' => 'xt36-partial-fail-key'])
            ->assertCreated()
            ->json();

        $byModule = collect($exportRes['batches'])->keyBy('moduleKey');
        $this->assertSame('exported', $byModule['waste']['status']);
        $this->assertSame('failed', $byModule['inventory']['status']);
        $this->assertNotSame($byModule['waste']['batchId'], $byModule['inventory']['batchId']);
        $this->assertTrue((bool) $sale->fresh()->erp_posted);
        $this->assertFalse((bool) $expense->fresh()->erp_posted);

        // Retrying the already-exported waste batch fails closed (409)
        $this->actingAs($this->headA, 'sanctum')
            ->postJson('/api/v1/erp/batches/'.$byModule['waste']['batchId'].'/retry', [], ['Idempotency-Key' => 'xt36-retry-exported-waste'])
            ->assertStatus(409);

        // Clear outage and retry ONLY the failed inventory batch
        config()->set('asab.erp.force_fail', false);
        $retryRes = $this->actingAs($this->headA, 'sanctum')
            ->postJson('/api/v1/erp/batches/'.$byModule['inventory']['batchId'].'/retry', [], ['Idempotency-Key' => 'xt36-retry-failed-inv'])
            ->assertOk()
            ->json();

        $this->assertSame('exported', $retryRes['status']);
        $this->assertTrue((bool) $expense->fresh()->erp_posted);
        $this->assertSame(2, ErpBatch::count());
        $this->assertSame(2, ApprovalStep::where('stage_id', 'erp')->count());
    }

    public function test_xt36_in_flight_concurrent_replay_with_branch_filter_fails_closed_with_409_and_creates_single_batch(): void
    {
        $day = '2026-12-14 12:00:00';
        $opA1 = $this->makePendingOp($this->branchA, 'waste', 10000, $day, 'XT36-INF-A1');
        $opA2 = $this->makePendingOp($this->branchA, 'waste', 15000, $day, 'XT36-INF-A2');
        $opB1 = $this->makePendingOp($this->branchB, 'waste', 20000, $day, 'XT36-INF-B1');

        foreach ([$opA1, $opA2, $opB1] as $op) {
            $this->actingAs($this->accountant, 'sanctum')
                ->postJson('/api/v1/company/me/operations/'.$op->id.'/approve')
                ->assertOk();

            $this->actingAs($this->headA, 'sanctum')
                ->postJson('/api/v1/company/me/operations/'.$op->id.'/final-approve', [], [
                    'Idempotency-Key' => 'xt36-inf-final-'.$op->id,
                ])
                ->assertOk();
        }

        // Branch-filtered preview returns only Branch A's operations
        $previewA = $this->actingAs($this->headA, 'sanctum')
            ->getJson('/api/v1/company/me/erp/preview?moduleKey=waste&branchId='.$this->branchA->id)
            ->assertOk()
            ->json();

        $this->assertEqualsCanonicalizing([$opA1->id, $opA2->id], collect($previewA['data'])->pluck('id')->all());

        // Simulate an in-flight POST /api/v1/erp/batches holding the idempotency reservation
        // while a concurrent duplicate replay arrives with the exact same Idempotency-Key.
        $allIds = [$opA1->id, $opA2->id, $opB1->id];
        $concurrentKey = 'xt36-inflight-key-'.Str::uuid();

        $inFlightDuplicateStatus = null;
        $inFlightDuplicateCode = null;
        $inFlightRetryAfter = null;
        $reentered = false;

        $realService = app(ErpBatchService::class);
        $probeService = new class(
            app(\Modules\Admin\Services\RealtimeBroadcaster::class),
            function () use (
                $allIds,
                $concurrentKey,
                &$inFlightDuplicateStatus,
                &$inFlightDuplicateCode,
                &$inFlightRetryAfter,
                &$reentered,
            ): void {
                if ($reentered) {
                    return;
                }
                $reentered = true;

                // While the primary request is in-flight (reservation status = 'processing'),
                // a concurrent duplicate replay with the same Idempotency-Key must fail closed with 409.
                $dupRes = $this->actingAs($this->headA, 'sanctum')
                    ->postJson('/api/v1/erp/batches', ['operationIds' => $allIds], ['Idempotency-Key' => $concurrentKey]);

                $inFlightDuplicateStatus = $dupRes->getStatusCode();
                $inFlightDuplicateCode = $dupRes->json('error.code');
                $inFlightRetryAfter = $dupRes->headers->get('Retry-After');
            },
        ) extends ErpBatchService {
            private \Closure $onExport;

            public function __construct(
                \Modules\Admin\Services\RealtimeBroadcaster $rt,
                \Closure $onExport,
            ) {
                parent::__construct($rt);
                $this->onExport = $onExport;
            }

            public function export(array $input, AsabUser $actor, bool $requireExactBatchMembership = false): \Illuminate\Support\Collection
            {
                ($this->onExport)();

                return parent::export($input, $actor, $requireExactBatchMembership);
            }
        };
        app()->instance(ErpBatchService::class, $probeService);

        try {
            $primaryBody = $this->actingAs($this->headA, 'sanctum')
                ->postJson('/api/v1/erp/batches', ['operationIds' => $allIds], ['Idempotency-Key' => $concurrentKey])
                ->assertCreated()
                ->json();
        } finally {
            app()->instance(ErpBatchService::class, $realService);
        }

        $this->assertSame(409, $inFlightDuplicateStatus);
        $this->assertSame('IDEMPOTENCY_IN_PROGRESS', $inFlightDuplicateCode);
        $this->assertNotNull($inFlightRetryAfter);
        $this->assertSame('exported', $primaryBody['batches'][0]['status']);

        // After completion, a subsequent replay with the same key returns the identical batch
        $completedReplay = $this->actingAs($this->headA, 'sanctum')
            ->postJson('/api/v1/erp/batches', ['operationIds' => $allIds], ['Idempotency-Key' => $concurrentKey])
            ->assertCreated()
            ->json();

        $this->assertSame($primaryBody['batches'][0]['batchId'], $completedReplay['batches'][0]['batchId']);
        $this->assertSame(1, ErpBatch::count());
        $this->assertSame(3, Operation::where('erp_posted', true)->count());
        $this->assertSame(3, ApprovalStep::where('stage_id', 'erp')->count());
    }

    private function makePendingOp(Branch $branch, string $module, int $amount, string $date, string $publicId): Operation
    {
        return Operation::create([
            'public_id' => $publicId.'-'.strtoupper(Str::random(4)),
            'company_id' => $this->company->id,
            'branch_id' => $branch->id,
            'module_key' => $module,
            'amount' => $amount,
            'match' => 'exact',
            'status' => Operation::STATUS_PENDING,
            'erp_posted' => false,
            'operation_date' => $date,
        ]);
    }

    private function makeUser(string $prefix, string $role): AsabUser
    {
        $user = AsabUser::create([
            'company_id' => $this->company->id,
            'name' => $prefix,
            'email' => $prefix.'-'.Str::uuid().'@erp.test',
            'password' => 'synthetic-test-password',
            'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $user->id, 'role_key' => $role, 'scope' => 'all', 'branch_ids' => []]);
        CompanyUser::create(['user_id' => $user->id, 'company_id' => $this->company->id, 'role_key' => $role, 'status' => 'active']);

        return $user;
    }
}
