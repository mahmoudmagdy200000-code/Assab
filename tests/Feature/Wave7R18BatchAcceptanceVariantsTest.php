<?php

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
 * Local synthetic acceptance variants for XT-33 and XT-35.
 * The connector is the application's configured mock; this test never reaches ERP.
 */
class Wave7R18BatchAcceptanceVariantsTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $company;

    private Branch $branch;

    private AsabUser $head;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertProjectRuntimeSources();

        $this->company = AsabCompany::create(['name' => 'R18 Batch Synthetic Co', 'plan' => 'Professional', 'status' => 'active']);
        $brand = AsabBrand::create(['company_id' => $this->company->id, 'name' => 'R18 Batch Synthetic Brand', 'status' => 'active']);
        $this->branch = Branch::factory()->create(['asab_brand_id' => $brand->id, 'asab_company_id' => $this->company->id]);
        $this->head = $this->user('head-r18-batch', 'head');
    }

    public function test_xt33_mixed_selection_exports_only_final_eligible_and_preserves_pending_dispute_and_rejection_reason(): void
    {
        $salesEligible = $this->operation('sales', '2026-12-14 09:00:00', 1100, Operation::STATUS_FINAL);
        $expenseEligible = $this->operation('expenses', '2026-12-14 10:00:00', 2200, Operation::STATUS_FINAL);
        $pendingDisputed = $this->operation('sales', '2026-12-14 11:00:00', 3300, Operation::STATUS_PENDING, [
            'match' => 'diff',
            'diff_note' => 'R18 synthetic disputed reason; not cleared for export',
        ]);
        $rejected = $this->operation('purchases', '2026-12-14 12:00:00', 4400, Operation::STATUS_REJECTED, [
            'reject_reason' => 'R18 synthetic rejection reason; preserve for review',
        ]);

        $response = $this->asHead()->postJson('/api/v1/erp/batches', [
            'operationIds' => [$salesEligible->id, $expenseEligible->id, $pendingDisputed->id, $rejected->id],
        ])->assertCreated()->json();

        $this->assertSame(2, $response['count']);
        $batches = collect($response['batches'])->keyBy('moduleKey');
        $this->assertSame(['expenses', 'sales'], $batches->keys()->sort()->values()->all());
        $this->assertSame([$salesEligible->id], $batches['sales']['operationIds']);
        $this->assertSame([$expenseEligible->id], $batches['expenses']['operationIds']);
        $this->assertSame('exported', $batches['sales']['status']);
        $this->assertSame('exported', $batches['expenses']['status']);
        $this->assertTrue((bool) $salesEligible->fresh()->erp_posted);
        $this->assertTrue((bool) $expenseEligible->fresh()->erp_posted);
        $this->assertFalse((bool) $pendingDisputed->fresh()->erp_posted);
        $this->assertFalse((bool) $rejected->fresh()->erp_posted);
        $this->assertSame(Operation::STATUS_PENDING, $pendingDisputed->fresh()->status);
        $this->assertSame('R18 synthetic disputed reason; not cleared for export', $pendingDisputed->fresh()->diff_note);
        $this->assertSame(Operation::STATUS_REJECTED, $rejected->fresh()->status);
        $this->assertSame('R18 synthetic rejection reason; preserve for review', $rejected->fresh()->reject_reason);
        $this->assertSame(2, ErpBatch::count(), 'Pending/rejected groups must not create export batches.');
        $this->assertSame(2, ApprovalStep::where('stage_id', 'erp')->count());
    }

    public function test_xt35_seven_operations_six_groups_surfaces_exact_partial_failure_and_retries_only_failed_group(): void
    {
        $dayOne = '2026-12-14';
        $dayTwo = '2026-12-13';
        $operations = [
            $this->operation('sales', $dayOne.' 09:00:00', 1000, Operation::STATUS_FINAL),
            $this->operation('sales', $dayOne.' 10:00:00', 2000, Operation::STATUS_FINAL),
            $this->operation('purchases', $dayOne.' 11:00:00', 3000, Operation::STATUS_FINAL),
            $this->operation('expenses', $dayOne.' 12:00:00', 4000, Operation::STATUS_FINAL),
            $this->operation('inventory', $dayOne.' 13:00:00', 5000, Operation::STATUS_FINAL),
            $this->operation('waste', $dayOne.' 14:00:00', 6000, Operation::STATUS_FINAL),
            $this->operation('sales', $dayTwo.' 09:00:00', 7000, Operation::STATUS_FINAL),
        ];

        config()->set('asab.erp.force_fail', ['purchases']);
        $response = $this->asHead()->postJson('/api/v1/erp/batches', [
            'operationIds' => collect($operations)->pluck('id')->all(),
        ])->assertCreated()->json();

        $this->assertSame(6, $response['count'], 'Seven operations across six day/module groups must yield six batches.');
        $this->assertSame(28000, $response['totalAmountHalalas']);
        $batches = collect($response['batches']);
        $this->assertCount(6, $batches);
        $this->assertSame(6, $batches->pluck('batchId')->unique()->count());
        $this->assertSame(7, $batches->sum('operationCount'));
        $this->assertSame(1, $batches->where('status', 'failed')->count());
        $this->assertSame(5, $batches->where('status', 'exported')->count());
        $failed = $batches->firstWhere('status', 'failed');
        $this->assertSame('purchases', $failed['moduleKey']);
        $purchaseOperation = $operations[2];
        $this->assertSame([$purchaseOperation->id], $failed['operationIds']);
        $this->assertFalse((bool) $purchaseOperation->fresh()->erp_posted);
        $this->assertNull($purchaseOperation->fresh()->erp_batch_id);
        $this->assertSame(6, Operation::where('erp_posted', true)->count());
        $this->assertSame(6, ApprovalStep::where('stage_id', 'erp')->count());
        foreach ($batches->where('status', 'exported') as $exported) {
            $this->assertTrue((bool) data_get($exported, 'erpResponse.mock'), 'The connector must be the local mock.');
            $this->assertNotEmpty($exported['operationIds']);
        }

        config()->set('asab.erp.force_fail', false);
        $retried = $this->asHead()->postJson('/api/v1/erp/batches/'.$failed['batchId'].'/retry')
            ->assertOk()->assertJsonPath('status', 'exported')->json();
        $this->assertSame([$purchaseOperation->id], $retried['operationIds']);
        $this->assertTrue((bool) $purchaseOperation->fresh()->erp_posted);
        $this->assertSame($failed['batchId'], $purchaseOperation->fresh()->erp_batch_id);
        $this->assertSame(7, Operation::where('erp_posted', true)->count());
        $this->assertSame(7, ApprovalStep::where('stage_id', 'erp')->count(), 'Each operation receives exactly one ERP approval step.');

        // A second retry of the failed-then-exported group must have no effect.
        $this->asHead()->postJson('/api/v1/erp/batches/'.$failed['batchId'].'/retry')
            ->assertStatus(409)->assertJsonPath('error.code', 'BATCH_NOT_FAILED');
        $this->assertSame(7, Operation::where('erp_posted', true)->count());
        $this->assertSame(7, ApprovalStep::where('stage_id', 'erp')->count());
        $this->assertSame(6, ErpBatch::where('status', 'exported')->count());
        $this->assertSame(0, ErpBatch::where('status', 'failed')->count());
    }

    private function operation(string $module, string $date, int $amount, string $status, array $overrides = []): Operation
    {
        return Operation::create(array_merge([
            'public_id' => strtoupper(Str::random(12)),
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'module_key' => $module,
            'amount' => $amount,
            'match' => 'exact',
            'status' => $status,
            'erp_posted' => false,
            'operation_date' => $date,
        ], $overrides));
    }

    private function user(string $emailPrefix, string $role): AsabUser
    {
        $user = AsabUser::create([
            'company_id' => $this->company->id,
            'name' => $role,
            'email' => $emailPrefix.'-'.Str::uuid().'@erp.test',
            'password' => 'synthetic-test-password',
            'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $user->id, 'role_key' => $role, 'scope' => 'all', 'branch_ids' => []]);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $user->id, 'role_key' => $role, 'status' => 'active']);

        return $user;
    }

    private function asHead()
    {
        return $this->actingAs($this->head, 'sanctum');
    }

    private function assertProjectRuntimeSources(): void
    {
        $output = (string) (getenv('WAVE7_TEST_OUTPUT_DIR') ?: getenv('WAVE7_R02_AGENT1_OUTPUT_DIR'));
        $this->assertNotSame('', $output, 'Dedicated test evidence output directory is required.');
        $root = realpath(base_path());
        $this->assertIsString($root);
        $prefix = rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        $autoloadRelative = (string) (getenv('WAVE7_TEST_AUTOLOAD_PATH') ?: 'vendor/autoload.php');
        $autoload = realpath(base_path($autoloadRelative));
        $this->assertIsString($autoload, "Configured Composer autoload must exist: {$autoloadRelative}");
        $classes = [
            ErpBatchService::class,
            \Modules\Admin\Http\Controllers\Head\HeadController::class,
            Operation::class,
            ErpBatch::class,
        ];
        $sources = [];
        foreach ($classes as $class) {
            $path = (new \ReflectionClass($class))->getFileName();
            $real = is_string($path) ? realpath($path) : false;
            $this->assertIsString($real, "Runtime source path is unavailable for {$class}.");
            $this->assertStringStartsWith($prefix, $real, "Runtime class {$class} must load from this project.");
            $relative = str_replace('\\', '/', substr($real, strlen($prefix)));
            $sources[$relative] = ['runtime_path' => $real, 'sha256' => strtoupper(hash_file('sha256', $real))];
        }
        $record = ['project_root' => $root, 'autoload' => $autoload, 'sources' => $sources];
        $this->assertNotFalse(file_put_contents($output.DIRECTORY_SEPARATOR.'runtime-source-origin-batches.json', json_encode($record, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL));
    }
}
