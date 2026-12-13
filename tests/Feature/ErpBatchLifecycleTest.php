<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\ErpBatch;
use Modules\Admin\Models\Operation;
use Modules\Branch\Models\Branch;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * T10 §14.3 ERP-1..3 — batch conformance (per day × module), the
 * ready → exported | failed lifecycle, retry, the admin export screen, and the
 * tenant/role hardening of the shared ERP endpoints.
 */
class ErpBatchLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $company;

    private Branch $branch;

    private AsabUser $head;

    private AsabUser $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = AsabCompany::create(['name' => 'Erp Co', 'plan' => 'Professional', 'status' => 'active']);
        $brand = AsabBrand::create(['company_id' => $this->company->id, 'name' => 'براند', 'sub_status' => 'active', 'status' => 'active']);
        $this->branch = Branch::factory()->create(['asab_brand_id' => $brand->id, 'asab_company_id' => $this->company->id]);

        $this->head = $this->user($this->company->id, 'head@erp.test', 'head');
        $this->admin = $this->user($this->company->id, 'admin@erp.test', 'admin');
    }

    private function user(string $companyId, string $email, string $role): AsabUser
    {
        $u = AsabUser::create(['company_id' => $companyId, 'name' => $role, 'email' => $email, 'password' => 'secret-password', 'status' => 'active']);
        AsabUserRole::create(['user_id' => $u->id, 'role_key' => $role, 'scope' => 'all', 'branch_ids' => []]);
        CompanyUser::create([
            'company_id' => $companyId,
            'user_id' => $u->id,
            'role_key' => $role,
            'status' => 'active',
        ]);

        return $u;
    }

    private function finalOp(string $module, $date, int $amount = 100000, ?string $companyId = null, ?string $branchId = null): Operation
    {
        return Operation::create([
            'public_id' => strtoupper(Str::random(12)),
            'company_id' => $companyId ?? $this->company->id,
            'branch_id' => $branchId ?? $this->branch->id,
            'module_key' => $module,
            'amount' => $amount,
            'match' => 'exact',
            'status' => Operation::STATUS_FINAL,
            'erp_posted' => false,
            'operation_date' => $date,
        ]);
    }

    private function approvedLegacySales(AsabUser $accountant, int $amount = 100000): Operation
    {
        $uploader = $this->user($this->company->id, 'uploader-'.Str::uuid().'@erp.test', 'branch');
        $uploader->roleAssignments()->where('role_key', 'branch')->firstOrFail()->update([
            'scope' => 'branch',
            'branch_ids' => [$this->branch->id],
        ]);

        $response = $this->actingAs($uploader, 'sanctum')
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/company/me/branch/upload', [
                'reportType' => 'sales',
                'salesHalalas' => $amount,
            ])
            ->assertCreated();

        $operation = Operation::findOrFail($response->json('createdOperationId'));

        $this->asHead()->getJson("/api/v1/operations/{$operation->id}")
            ->assertOk()
            ->assertJsonPath('workflowKind', 'legacy_sales');

        $this->actingAs($accountant, 'sanctum')
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/operations/{$operation->id}/approve")
            ->assertOk()
            ->assertJsonPath('status', Operation::STATUS_APPROVED);

        $this->assertSame($accountant->id, $operation->fresh()->approved_by_id);

        return $operation->fresh();
    }

    private function asHead()
    {
        return $this->actingAs($this->head, 'sanctum');
    }

    private function asAdmin()
    {
        return $this->actingAs($this->admin, 'sanctum');
    }

    // ── T10.5 per day × module batches ──────────────────────────────────────────

    public function test_export_splits_into_one_batch_per_day_and_module(): void
    {
        $day1 = now();
        $day2 = now()->subDay();
        $this->finalOp('sales', $day1, 100000);
        $this->finalOp('expenses', $day1, 20000);
        $this->finalOp('sales', $day2, 50000);
        $this->finalOp('expenses', $day2, 30000);

        $body = $this->asHead()->postJson('/api/v1/erp/batches', [])->assertStatus(201)->json();

        $this->assertSame(4, $body['count']);
        $this->assertSame(4, ErpBatch::count());
        foreach ($body['batches'] as $b) {
            $this->assertStringStartsWith('EXP-', $b['batchId']);
            $this->assertSame('exported', $b['status']);
            $this->assertSame(1, $b['operationCount']);
        }
        $this->assertSame(4, Operation::where('erp_posted', true)->count());
    }

    public function test_export_with_no_eligible_ops_is_422(): void
    {
        $this->asHead()->postJson('/api/v1/erp/batches', [])
            ->assertStatus(422)->assertJsonPath('error.code', 'NO_ELIGIBLE_OPS');
    }

    /**
     * Review finding: a single-op export must not flip the whole pre-seeded
     * (day × module) ready batch to exported while stranding its other members.
     * Posting one member posts the full batch (day × module is the ERP unit).
     */
    public function test_single_op_export_posts_the_full_day_module_batch(): void
    {
        $accountant = $this->user($this->company->id, 'acc-strand@erp.test', 'accountant');
        $op1 = $this->approvedLegacySales($accountant);
        $op2 = $this->approvedLegacySales($accountant);
        // Final-approve both → one ready batch (day × sales) holding [op1, op2].
        $this->asHead()->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/operations/{$op1->id}/final-approve")->assertOk();
        $this->asHead()->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/operations/{$op2->id}/final-approve")->assertOk();
        $this->assertSame(2, ErpBatch::where('status', 'ready')->first()->operation_count);

        // Export just op1 (post-to-erp single op) → the whole batch exports.
        $this->actingAs($this->head, 'sanctum')
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/company/me/operations/{$op1->id}/post-to-erp")->assertOk();

        $this->assertTrue((bool) $op1->fresh()->erp_posted);
        $this->assertTrue((bool) $op2->fresh()->erp_posted); // not stranded
        $this->assertSame('exported', ErpBatch::first()->status);
    }

    public function test_branch_filtered_preview_selection_cannot_export_a_larger_ready_batch(): void
    {
        $brand = AsabBrand::where('company_id', $this->company->id)->firstOrFail();
        $otherBranch = Branch::factory()->create([
            'asab_brand_id' => $brand->id,
            'asab_company_id' => $this->company->id,
        ]);
        $day = now()->toDateString();
        $branchAOp = $this->finalOp('sales', $day, 100000, $this->company->id, $this->branch->id);
        $branchBOp = $this->finalOp('sales', $day, 200000, $this->company->id, $otherBranch->id);

        $service = app(\Modules\Admin\Services\ErpBatchService::class);
        $batchA = $service->addToReadyBatch($branchAOp, $this->head);
        $batchB = $service->addToReadyBatch($branchBOp, $this->head);
        $this->assertSame($batchA->id, $batchB->id);

        $preview = $this->actingAs($this->head, 'sanctum')
            ->getJson('/api/v1/company/me/erp/preview?branchId='.$this->branch->id)
            ->assertOk();
        $previewIds = collect($preview->json('data'))->pluck('id')->all();
        $this->assertSame([$branchAOp->id], $previewIds);
        $persistedIds = \Illuminate\Support\Facades\DB::table('asab_erp_batch_operations')
            ->where('batch_id', $batchA->id)->pluck('operation_id')->map(fn ($id) => (string) $id)->sort()->values()->all();
        $expectedPersistedIds = collect([$branchAOp->id, $branchBOp->id])->map(fn ($id) => (string) $id)->sort()->values()->all();
        $this->assertSame($expectedPersistedIds, $persistedIds);
        $this->assertNotSame($previewIds, $persistedIds);

        $this->actingAs($this->head, 'sanctum')
            ->postJson('/api/v1/erp/batches', ['operationIds' => $previewIds])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'BATCH_SELECTION_MISMATCH');

        $this->assertFalse((bool) $branchAOp->fresh()->erp_posted);
        $this->assertFalse((bool) $branchBOp->fresh()->erp_posted);
        $this->assertSame('ready', $batchA->fresh()->status);
        $remainingIds = \Illuminate\Support\Facades\DB::table('asab_erp_batch_operations')
            ->where('batch_id', $batchA->id)->pluck('operation_id')->map(fn ($id) => (string) $id)->sort()->values()->all();
        $this->assertSame($persistedIds, $remainingIds);
    }

    // ── T10.5/10.6 lifecycle: ready → exported → failed → retry ──────────────────

    public function test_final_approve_seeds_a_ready_batch(): void
    {
        // An approved op final-approved through the pipeline seeds a ready batch.
        $accountant = $this->user($this->company->id, 'acc@erp.test', 'accountant');
        $op = $this->approvedLegacySales($accountant);

        $this->asHead()->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/operations/{$op->id}/final-approve")->assertOk();

        $batch = ErpBatch::where('module_key', 'sales')->where('status', 'ready')->first();
        $this->assertNotNull($batch);
        $this->assertSame(1, $batch->operation_count);
        $this->assertFalse((bool) $op->fresh()->erp_posted); // ready, not yet exported
    }

    public function test_failed_export_then_retry_succeeds(): void
    {
        $this->finalOp('sales', now(), 100000);

        config()->set('asab.erp.force_fail', true);
        $create = $this->asHead()->postJson('/api/v1/erp/batches', [])->assertStatus(201)->json();
        $batchId = $create['batchId'];
        $this->assertSame('failed', $create['status']);
        $this->assertSame(0, Operation::where('erp_posted', true)->count());

        config()->set('asab.erp.force_fail', false);
        $this->asHead()->postJson("/api/v1/erp/batches/{$batchId}/retry")
            ->assertOk()->assertJsonPath('status', 'exported');
        $this->assertSame(1, Operation::where('erp_posted', true)->count());

        // Retry on a non-failed batch → 409.
        $this->asHead()->postJson("/api/v1/erp/batches/{$batchId}/retry")
            ->assertStatus(409)->assertJsonPath('error.code', 'BATCH_NOT_FAILED');
    }

    // ── T10.8 downloads + role hardening ────────────────────────────────────────

    public function test_xlsx_download_is_a_spreadsheet_and_role_guarded(): void
    {
        $this->finalOp('sales', now());
        $batchId = $this->asHead()->postJson('/api/v1/erp/batches', [])->json('batchId');

        $this->asHead()->get("/api/v1/erp/batches/{$batchId}/download.xlsx")
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        // A non-head/admin role cannot read batch status/downloads.
        $accountant = $this->user($this->company->id, 'acc2@erp.test', 'accountant');
        $this->actingAs($accountant, 'sanctum')->getJson("/api/v1/erp/batches/{$batchId}/status")->assertStatus(403);
    }

    public function test_g08_batch_workbook_preserves_signed_halala_amounts(): void
    {
        $operations = [
            $this->finalOp('sales', now(), 10926),
            $this->finalOp('sales', now(), -5025),
            $this->finalOp('sales', now(), 1),
        ];
        $expectedAmounts = collect($operations)
            ->mapWithKeys(fn (Operation $operation) => [$operation->public_id => (int) $operation->amount])
            ->sortKeys()
            ->all();

        $create = $this->asHead()->postJson('/api/v1/erp/batches', [
            'operationIds' => array_map(fn (Operation $operation) => $operation->id, $operations),
        ])->assertCreated()->json();

        $this->assertSame(1, $create['count']);
        $this->assertSame(5902, $create['totalAmountHalalas']);
        $batchId = $create['batchId'];

        $apiAmounts = collect(
            $this->asHead()->getJson("/api/v1/erp/batches/{$batchId}/download.json")
                ->assertOk()
                ->json('operations'),
        )->mapWithKeys(fn (array $operation) => [$operation['publicId'] => (int) $operation['amount']])
            ->sortKeys()
            ->all();
        $this->assertSame($expectedAmounts, $apiAmounts, 'The download API must retain each stored signed amount.');

        $xlsxResponse = $this->asHead()->get("/api/v1/erp/batches/{$batchId}/download.xlsx")
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $xlsxPath = $xlsxResponse->baseResponse->getFile()->getPathname();
        $spreadsheet = null;

        try {
            $spreadsheet = IOFactory::load($xlsxPath);
            $rows = $spreadsheet->getActiveSheet()->toArray(null, true, false, false);
            $this->assertSame('المبلغ (هللة)', $rows[0][3]);

            $workbookAmounts = [];
            foreach (array_slice($rows, 1) as $row) {
                $this->assertTrue(
                    is_int($row[3]) || is_float($row[3]),
                    'Workbook halala values must be numeric cells, not formatted strings.',
                );
                $workbookAmounts[$row[0]] = (float) $row[3];
            }
            ksort($workbookAmounts);

            $expectedWorkbookAmounts = array_map(static fn (int $amount) => (float) $amount, $apiAmounts);
            $this->assertSame($expectedWorkbookAmounts, $workbookAmounts, 'The XLSX must preserve the exact signed halala values for every operation.');
        } finally {
            $spreadsheet?->disconnectWorksheets();
            if (is_file($xlsxPath)) {
                @unlink($xlsxPath);
            }
        }
    }

    // ── T10.7 admin ERP screen ──────────────────────────────────────────────────

    public function test_admin_erp_summary_log_and_bulk_export(): void
    {
        // One ready batch (seed via final-approve), one approved op (awaitingHead).
        $accountant = $this->user($this->company->id, 'acc3@erp.test', 'accountant');
        $approved = $this->approvedLegacySales($accountant);
        $this->asHead()->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/operations/{$approved->id}/final-approve")->assertOk();

        $summary = $this->asAdmin()->getJson('/api/v1/admin/erp/summary')->assertOk()->json();
        $this->assertSame(1, $summary['kpis']['ready']);
        $this->assertSame(0, $summary['kpis']['awaitingHead']);
        $this->assertTrue($summary['connection']['ok']);

        $this->asAdmin()->getJson('/api/v1/admin/erp/batches?status=ready')->assertOk()
            ->assertJsonPath('meta.total', 1);

        $export = $this->asAdmin()->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/erp/export', ['allReady' => true])->assertOk()->json();
        $this->assertSame(1, $export['count']);
        $this->assertSame('exported', ErpBatch::first()->status);

        // Accountant cannot reach the admin screen.
        $this->actingAs($accountant, 'sanctum')->getJson('/api/v1/admin/erp/summary')->assertStatus(403);
    }

    // ── Tenant isolation ─────────────────────────────────────────────────────────

    public function test_tenant_isolation_on_batches(): void
    {
        // Company B batch.
        $companyB = AsabCompany::create(['name' => 'B', 'plan' => 'Professional', 'status' => 'active']);
        $brandB = AsabBrand::create(['company_id' => $companyB->id, 'name' => 'بب', 'sub_status' => 'active', 'status' => 'active']);
        $branchB = Branch::factory()->create(['asab_brand_id' => $brandB->id, 'asab_company_id' => $companyB->id]);
        $headB = $this->user($companyB->id, 'headb@erp.test', 'head');
        $this->finalOp('sales', now(), 100000, $companyB->id, $branchB->id);
        $bBatchId = $this->actingAs($headB, 'sanctum')->postJson('/api/v1/erp/batches', [])->json('batchId');

        // Company A head cannot see company B's batch.
        $this->asHead()->getJson("/api/v1/erp/batches/{$bBatchId}/status")->assertStatus(404);
        $this->asHead()->getJson('/api/v1/head/erp/batches')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_g09_previous_batches_keep_filters_stable_tie_order_and_all_21_rows_across_pages(): void
    {
        $createdAt = now()->startOfMinute();
        $batchIds = [];

        for ($sequence = 1; $sequence <= 21; $sequence++) {
            $id = sprintf('00000000-0000-4000-8000-%012d', $sequence);
            $batchIds[] = $id;
            ErpBatch::unguarded(fn () => ErpBatch::create([
                'id' => $id,
                'batch_id' => sprintf('G09-%03d', $sequence),
                'company_id' => $this->company->id,
                'module_key' => 'sales',
                'batch_date' => '2026-12-13',
                'operation_count' => 1,
                'total_amount' => 10926,
                'status' => 'exported',
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]));
        }

        ErpBatch::create([
            'batch_id' => 'G09-IGNORED-MODULE',
            'company_id' => $this->company->id,
            'module_key' => 'purchases',
            'batch_date' => '2026-12-13',
            'operation_count' => 1,
            'total_amount' => 1,
            'status' => 'exported',
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
        ErpBatch::create([
            'batch_id' => 'G09-IGNORED-STATUS',
            'company_id' => $this->company->id,
            'module_key' => 'sales',
            'batch_date' => '2026-12-13',
            'operation_count' => 1,
            'total_amount' => 1,
            'status' => 'failed',
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        $filter = 'moduleKey=sales&status=exported&dateFrom=2026-12-13&dateTo=2026-12-13&pageSize=20';
        $newer = $this->asHead()->getJson("/api/v1/head/erp/batches?{$filter}&page=1")->assertOk();
        $older = $this->asHead()->getJson("/api/v1/head/erp/batches?{$filter}&page=2")->assertOk();

        $newer->assertJsonPath('meta.page', 1)
            ->assertJsonPath('meta.pageSize', 20)
            ->assertJsonPath('meta.total', 21)
            ->assertJsonPath('meta.totalPages', 2);
        $older->assertJsonPath('meta.page', 2)
            ->assertJsonPath('meta.total', 21)
            ->assertJsonPath('meta.totalPages', 2);

        $listedIds = array_merge(
            array_column($newer->json('data'), 'id'),
            array_column($older->json('data'), 'id'),
        );
        $this->assertSame(array_reverse($batchIds), $listedIds, 'Tied timestamps must have a stable descending ID order with no gaps or duplicates.');
    }

    public function test_g07_multi_group_export_surfaces_actual_batch_ids_statuses_and_failed_only_retry(): void
    {
        $day = now()->toDateString();
        $salesOp = $this->finalOp('sales', $day, 100000);
        $purchasesOp = $this->finalOp('purchases', $day, 200000);

        config()->set('asab.erp.force_fail', ['purchases']);
        $create = $this->asHead()->postJson('/api/v1/erp/batches', [
            'operationIds' => [$salesOp->id, $purchasesOp->id],
        ])->assertStatus(201)->json();

        $this->assertSame(2, $create['count']);
        $batches = collect($create['batches']);
        $this->assertCount(2, $batches);

        $salesBatch = $batches->firstWhere('moduleKey', 'sales');
        $purchasesBatch = $batches->firstWhere('moduleKey', 'purchases');
        $this->assertNotNull($salesBatch);
        $this->assertNotNull($purchasesBatch);
        $this->assertNotSame($salesBatch['batchId'], $purchasesBatch['batchId']);

        $this->assertSame('exported', $salesBatch['status']);
        $this->assertSame([$salesOp->id], $salesBatch['operationIds']);
        $this->assertTrue((bool) $salesOp->fresh()->erp_posted);
        $this->assertSame($salesBatch['batchId'], $salesOp->fresh()->erp_batch_id);

        $this->assertSame('failed', $purchasesBatch['status']);
        $this->assertSame([$purchasesOp->id], $purchasesBatch['operationIds']);
        $this->assertFalse((bool) $purchasesOp->fresh()->erp_posted);
        $this->assertNull($purchasesOp->fresh()->erp_batch_id);

        // Retrying the already-exported group must be rejected (no repeat).
        $this->asHead()->postJson("/api/v1/erp/batches/{$salesBatch['batchId']}/retry")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'BATCH_NOT_FAILED');

        // Ambiguous-response reread from persisted status and list endpoints.
        $this->asHead()->getJson("/api/v1/erp/batches/{$purchasesBatch['batchId']}/status")
            ->assertOk()
            ->assertJsonPath('batchId', $purchasesBatch['batchId'])
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('operationIds.0', $purchasesOp->id);

        // Retry only the failed batch after connector recovery.
        config()->set('asab.erp.force_fail', false);
        $this->asHead()->postJson("/api/v1/erp/batches/{$purchasesBatch['batchId']}/retry")
            ->assertOk()
            ->assertJsonPath('batchId', $purchasesBatch['batchId'])
            ->assertJsonPath('status', 'exported')
            ->assertJsonPath('operationIds.0', $purchasesOp->id);

        $this->assertTrue((bool) $purchasesOp->fresh()->erp_posted);
        $this->assertSame($purchasesBatch['batchId'], $purchasesOp->fresh()->erp_batch_id);

        $list = $this->asHead()->getJson('/api/v1/head/erp/batches')->assertOk()->json('data');
        $this->assertCount(2, $list);
        foreach ($list as $row) {
            $this->assertSame('exported', $row['status']);
            $this->assertNotEmpty($row['batchId']);
            $this->assertNotEmpty($row['operationIds']);
        }

        // Role & tenant boundaries remain enforced.
        $accountant = $this->user($this->company->id, 'acc-g07@erp.test', 'accountant');
        $this->actingAs($accountant, 'sanctum')
            ->getJson("/api/v1/erp/batches/{$purchasesBatch['batchId']}/status")
            ->assertStatus(403);
    }
}
