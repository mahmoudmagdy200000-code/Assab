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
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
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

    /** INTG-01 / DEC-01-03: reconcile posted operations to workbook + batch history. */
    public function test_credit_workbook_reconciles_final_sources_once_and_preserves_unapproved_rows(): void
    {
        $day = now()->startOfDay();
        $invoice = $this->finalOp('purchases', $day, 12345);
        $credit = $this->finalOp('purchases', $day, -2346);
        $unapproved = $this->finalOp('purchases', $day, 987);
        $unapproved->update(['status' => Operation::STATUS_APPROVED]);

        $batch = $this->asHead()->postJson('/api/v1/erp/batches', [])
            ->assertCreated()->assertJsonPath('count', 1)->json('batches.0');
        $baseUrl = '/api/v1/erp/batches/'.$batch['batchId'];
        $this->asHead()->getJson($baseUrl.'/status')->assertOk()
            ->assertJsonPath('operationCount', 2)
            ->assertJsonPath('totalAmountHalalas', 9999)
            ->assertJsonPath('status', 'exported');

        $download = $this->asHead()->get($baseUrl.'/download.xlsx')->assertOk();
        $workbook = (new Xlsx)->load($download->baseResponse->getFile()->getPathname());
        $sheet = $workbook->getActiveSheet();
        $this->assertSame('المبلغ (هللة)', $sheet->getCell('D1')->getFormattedValue());
        $this->assertSame(3, $sheet->getHighestDataRow());
        $amounts = [];
        foreach ([2, 3] as $row) {
            $amounts[$sheet->getCell("A{$row}")->getFormattedValue()] = $sheet->getCell("D{$row}")->getValue();
            $this->assertSame('purchases', $sheet->getCell("B{$row}")->getFormattedValue());
            $this->assertSame($this->branch->id, $sheet->getCell("C{$row}")->getFormattedValue());
        }
        $this->assertSame(12345, $amounts[$invoice->public_id] ?? null);
        $this->assertSame(-2346, $amounts[$credit->public_id] ?? null);

        $this->asHead()->postJson('/api/v1/erp/batches', [])->assertUnprocessable()
            ->assertJsonPath('error.code', 'NO_ELIGIBLE_OPS');
        $this->assertSame(1, ErpBatch::count());
        $this->assertTrue($invoice->fresh()->erp_posted);
        $this->assertTrue($credit->fresh()->erp_posted);
        $this->assertFalse($unapproved->fresh()->erp_posted);
        $this->assertSame(Operation::STATUS_APPROVED, $unapproved->fresh()->status);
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
}
