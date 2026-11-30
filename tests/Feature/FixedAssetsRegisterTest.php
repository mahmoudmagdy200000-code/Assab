<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Admin\Listeners\BridgeAssetToBranchReceipt;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\Asset;
use Modules\Admin\Models\Employee;
use Modules\Admin\Models\AssetDraft;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Operation;
use Modules\Admin\Services\OperationSequence;
use Modules\Branch\Models\Branch;
use Modules\FixedAssets\Models\PendingReceipt;
use Tests\TestCase;

/**
 * T05.4–T05.10 — convert-to-asset linkage and idempotency, draft lifecycle
 * guards, the register's list/edit contract and the per-company `FA-xxxx` id.
 */
class FixedAssetsRegisterTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $company;

    private Branch $branchA;

    private Branch $branchB;

    private AsabUser $accountant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = AsabCompany::create(['name' => 'FA Co', 'plan' => 'Professional', 'status' => 'active']);
        $brand = AsabBrand::create(['company_id' => $this->company->id, 'name' => 'براند', 'sub_status' => 'active', 'status' => 'active']);
        $this->branchA = Branch::factory()->create(['name' => 'فرع أ', 'asab_brand_id' => $brand->id, 'asab_company_id' => $this->company->id]);
        $this->branchB = Branch::factory()->create(['name' => 'فرع ب', 'asab_brand_id' => $brand->id, 'asab_company_id' => $this->company->id]);

        $this->accountant = AsabUser::create([
            'company_id' => $this->company->id, 'name' => 'محاسب', 'email' => 'acc@fa.test',
            'password' => 'secret-password', 'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $this->accountant->id, 'role_key' => 'accountant', 'scope' => 'all']);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $this->accountant->id,
            'role_key' => 'accountant',
            'status' => 'active',
        ]);
    }

    private function acc()
    {
        return $this->actingAs($this->accountant, 'sanctum');
    }

    /** A two-invoice expenses statement; invoice 0 is 11 500 halalas incl. VAT. */
    private function statement(?string $companyId = null, ?string $branchId = null): Operation
    {
        return Operation::create([
            'public_id' => OperationSequence::next('EXP'),
            'company_id' => $companyId ?? $this->company->id,
            'branch_id' => $branchId ?? $this->branchA->id,
            'module_key' => 'expenses',
            'payload' => ['invoices' => [
                ['invNum' => 'INV-1', 'vendor' => 'مورد', 'desc' => 'ثلاجة', 'date' => '2026-07-01', 'amountHalalas' => 11500],
                ['invNum' => 'INV-2', 'vendor' => 'مورد', 'desc' => 'فرن', 'date' => '2026-07-01', 'amountHalalas' => 5520000],
            ]],
            'amount' => 5531500, 'match' => 'exact', 'origin' => 'mobile',
            'status' => Operation::STATUS_PENDING, 'operation_date' => now(),
        ]);
    }

    private function wizard(array $overrides = []): array
    {
        return array_merge([
            'assetName' => 'ثلاجة عرض', 'category' => 'kitchen', 'usefulLifeMonths' => 48,
            'targetBranches' => [$this->branchA->id], 'custodian' => 'أحمد', 'qty' => 1,
        ], $overrides);
    }

    private function scopedAccountant(Branch $branch): AsabUser
    {
        $user = AsabUser::create([
            'company_id' => $this->company->id, 'name' => 'Scoped accountant',
            'email' => 'scoped+'.uniqid().'@fa.test', 'password' => 'secret-password', 'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $user->id, 'role_key' => 'accountant', 'scope' => 'branch', 'branch_ids' => [$branch->id]]);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $user->id, 'role_key' => 'accountant', 'status' => 'active']);
        return $user;
    }

    private function convert(Operation $op, array $overrides = [])
    {
        return $this->acc()->postJson(
            "/api/v1/company/me/expense-invoices/{$op->id}/convert-to-asset-draft", $this->wizard($overrides),
        );
    }

    // ── T05.4 conversion linkage ─────────────────────────────────────────────

    public function test_conversion_links_the_draft_to_its_invoice_and_capitalises_the_pre_tax_amount(): void
    {
        $op = $this->statement();

        $draft = $this->convert($op, ['invoiceIndex' => 0])->assertStatus(201)->json();

        $this->assertSame($op->id, $draft['expenseOpId']);
        $this->assertSame('INV-1', $draft['invNum']);
        $this->assertSame('ثلاجة', $draft['desc']);
        $this->assertSame('فرع أ', $draft['expenseBranch']);
        // VAT is reclaimable, never capitalised: 11 500 incl. → 10 000 pre-tax.
        $this->assertSame(10000, $draft['amountHalalas']);
        $this->assertSame('في انتظار التأكيد', $draft['statusLabelAr']);

        $invoice = $this->acc()->getJson("/api/v1/company/me/operations/{$op->id}")->assertOk()->json('expenses.invoices.0');
        $this->assertTrue($invoice['convertedToAsset']);
        $this->assertSame('محوّل', $invoice['convertedLabelAr']);
        $this->assertSame($draft['draftId'], $invoice['assetDraftId']);
    }

    public function test_an_invoice_converts_exactly_once(): void
    {
        $op = $this->statement();
        $this->convert($op, ['invoiceIndex' => 0])->assertStatus(201);

        $this->convert($op, ['invoiceIndex' => 0])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'INVOICE_ALREADY_CONVERTED')
            ->assertJsonPath('error.messageAr', 'الفاتورة محوّلة مسبقاً');

        $this->assertSame(1, AssetDraft::count());
    }

    public function test_sibling_invoices_of_the_same_statement_convert_independently(): void
    {
        $op = $this->statement();
        $this->convert($op, ['invoiceIndex' => 0])->assertStatus(201);
        $this->convert($op, ['invoiceIndex' => 1, 'assetName' => 'فرن'])->assertStatus(201);

        $this->assertSame(2, AssetDraft::count());
    }

    public function test_conversion_rejects_an_unsupported_useful_life(): void
    {
        $this->convert($this->statement(), ['usefulLifeMonths' => 30])->assertStatus(422);
        $this->assertSame(0, AssetDraft::count());
    }

    public function test_an_out_of_range_invoice_index_does_not_mint_a_draft(): void
    {
        $this->convert($this->statement(), ['invoiceIndex' => 9])
            ->assertStatus(422)->assertJsonPath('error.code', 'INVOICE_INDEX_OUT_OF_RANGE');
        $this->assertSame(0, AssetDraft::count());
    }

    public function test_a_statement_of_another_company_cannot_be_converted(): void
    {
        $other = AsabCompany::create(['name' => 'Other', 'plan' => 'Basic', 'status' => 'active']);
        $otherBranch = Branch::factory()->create(['name' => 'فرع غريب', 'asab_company_id' => $other->id]);

        $this->convert($this->statement($other->id, $otherBranch->id))->assertStatus(404);
        $this->assertSame(0, AssetDraft::count());
    }

    public function test_a_non_expenses_operation_cannot_be_converted(): void
    {
        $sales = Operation::create([
            'public_id' => OperationSequence::next('OPS'), 'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id, 'module_key' => 'sales', 'amount' => 1000,
            'match' => 'exact', 'origin' => 'mobile', 'status' => Operation::STATUS_PENDING, 'operation_date' => now(),
        ]);

        $this->convert($sales)->assertStatus(404);
    }

    // ── T05.5 depreciation ───────────────────────────────────────────────────

    public function test_the_draft_returns_the_wizard_step_two_summary(): void
    {
        $op = $this->statement();

        // Invoice 1 is 5 520 000 incl. → 4 800 000 pre-tax; over 48 months that
        // is 1 200 000 halalas a year.
        $draft = $this->convert($op, ['invoiceIndex' => 1, 'usefulLifeMonths' => 48])->assertStatus(201)->json();

        $this->assertSame(4800000, $draft['amountHalalas']);
        $this->assertArrayNotHasKey('annualDepreciationHalalas', $draft);
        $this->assertArrayNotHasKey('monthlyDepreciationHalalas', $draft);
        $this->assertSame(48, $draft['usefulLifeMonths']);
    }

    // ── T05.6 draft lifecycle ────────────────────────────────────────────────

    public function test_a_draft_confirms_once_and_mints_branches_times_qty_assets(): void
    {
        $op = $this->statement();
        $draft = $this->convert($op, ['targetBranches' => [$this->branchA->id, $this->branchB->id], 'qty' => 2])
            ->assertStatus(201)->json();

        $this->acc()->postJson("/api/v1/company/me/asset-drafts/{$draft['draftId']}/confirm")
            ->assertStatus(201)->assertJsonCount(4, 'createdAssets');
        $this->assertSame(4, Asset::count());

        $this->acc()->postJson("/api/v1/company/me/asset-drafts/{$draft['draftId']}/confirm")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'DRAFT_ALREADY_CONFIRMED');
        $this->assertSame(4, Asset::count());
    }

    public function test_invoice_value_is_distributed_exactly_in_halalas_across_branches_and_quantity(): void
    {
        $op = Operation::create([
            'public_id' => OperationSequence::next('EXP'), 'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id, 'module_key' => 'expenses',
            'payload' => ['invoices' => [['invNum' => 'INV-REMAINDER', 'desc' => 'Equip', 'amountHalalas' => 10001, 'vatHalalas' => 0]]],
            'amount' => 10001, 'match' => 'exact', 'origin' => 'mobile', 'status' => Operation::STATUS_PENDING, 'operation_date' => now(),
        ]);
        $draft = $this->convert($op, ['targetBranches' => [$this->branchA->id, $this->branchB->id], 'qty' => 2])->assertCreated()->json();

        $assets = $this->acc()->postJson("/api/v1/company/me/asset-drafts/{$draft['draftId']}/confirm")->assertCreated()->json('createdAssets');
        $costs = array_column($assets, 'cost');
        $this->assertSame([2501, 2500, 2500, 2500], $costs);
        $this->assertSame(10001, array_sum($costs));
        $this->assertSame(4, Asset::where('original_value_documented', true)->count());
    }

    public function test_invoice_draft_read_confirm_and_discard_require_source_and_every_target_branch(): void
    {
        $sourceOutsideScope = $this->convert($this->statement(null, $this->branchB->id), ['targetBranches' => [$this->branchA->id]])->assertCreated()->json();
        $allTargetsRequired = $this->convert($this->statement(), ['targetBranches' => [$this->branchA->id, $this->branchB->id]])->assertCreated()->json();
        $scoped = $this->scopedAccountant($this->branchA);

        $this->actingAs($scoped, 'sanctum')->postJson("/api/v1/company/me/expense-invoices/{$this->statement()->id}/convert-to-asset-draft", $this->wizard(['targetBranches' => [$this->branchB->id]]))->assertNotFound();

        $this->actingAs($scoped, 'sanctum')->getJson('/api/v1/accountant/asset-drafts')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($scoped, 'sanctum')->postJson("/api/v1/accountant/asset-drafts/{$sourceOutsideScope['draftId']}/confirm")->assertNotFound();
        $this->actingAs($scoped, 'sanctum')->postJson("/api/v1/company/me/asset-drafts/{$sourceOutsideScope['draftId']}/discard")->assertNotFound();
        $this->actingAs($scoped, 'sanctum')->postJson("/api/v1/company/me/asset-drafts/{$allTargetsRequired['draftId']}/confirm")->assertNotFound();
        $this->actingAs($scoped, 'sanctum')->deleteJson("/api/v1/accountant/asset-drafts/{$allTargetsRequired['draftId']}")->assertNotFound();

        $this->assertSame('draft', AssetDraft::where('draft_id', $sourceOutsideScope['draftId'])->value('status'));
        $this->assertSame('draft', AssetDraft::where('draft_id', $allTargetsRequired['draftId'])->value('status'));
        $this->assertSame(0, Asset::count());
    }

    public function test_head_accountant_is_read_only_on_asset_aliases_but_can_read_and_export(): void
    {
        $head = AsabUser::create(['company_id' => $this->company->id, 'name' => 'Head accountant', 'email' => 'head@fa.test', 'password' => 'secret-password', 'status' => 'active']);
        AsabUserRole::create(['user_id' => $head->id, 'role_key' => 'head', 'scope' => 'all']);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $head->id, 'role_key' => 'head', 'status' => 'active']);
        $op = $this->statement();
        $draft = $this->convert($op)->assertCreated()->json();
        $asset = Asset::create(['company_id' => $this->company->id, 'public_id' => 'FA-HEAD-1', 'name' => 'Head target', 'category' => 'kitchen', 'branch_id' => $this->branchA->id, 'cost' => 100, 'book_value' => 100, 'original_value_documented' => true, 'status' => 'pending_branch']);

        $this->actingAs($head, 'sanctum')->getJson('/api/v1/accountant/assets')->assertOk();
        $this->actingAs($head, 'sanctum')->get('/api/v1/accountant/assets/export?format=csv')->assertOk();
        $this->actingAs($head, 'sanctum')->postJson('/api/v1/accountant/assets', ['name' => 'No', 'category' => 'kitchen', 'branchId' => $this->branchA->id, 'cost' => 1])->assertForbidden();
        $this->actingAs($head, 'sanctum')->postJson('/api/v1/company/me/assets/import', [])->assertForbidden();
        $this->actingAs($head, 'sanctum')->getJson('/api/v1/accountant/assets/import/template')->assertForbidden();
        $this->actingAs($head, 'sanctum')->postJson('/api/v1/accountant/assets/import/not-a-batch/confirm', [])->assertForbidden();
        $this->actingAs($head, 'sanctum')->patchJson("/api/v1/company/me/assets/{$asset->id}", ['name' => 'No'])->assertForbidden();
        $this->actingAs($head, 'sanctum')->postJson("/api/v1/accountant/assets/{$asset->id}/confirm")->assertForbidden();
        $this->actingAs($head, 'sanctum')->postJson("/api/v1/accountant/assets/{$asset->id}/custody-transfer", [])->assertForbidden();
        $this->actingAs($head, 'sanctum')->postJson("/api/v1/company/me/expense-invoices/{$op->id}/convert-to-asset-draft", $this->wizard())->assertForbidden();
        $this->actingAs($head, 'sanctum')->postJson("/api/v1/accountant/expense-invoices/{$op->id}/convert-to-asset", $this->wizard())->assertForbidden();
        $this->actingAs($head, 'sanctum')->postJson("/api/v1/accountant/asset-drafts/{$draft['draftId']}/confirm")->assertForbidden();
        $this->actingAs($head, 'sanctum')->postJson("/api/v1/company/me/asset-drafts/{$draft['draftId']}/discard")->assertForbidden();

        $this->assertSame('draft', AssetDraft::where('draft_id', $draft['draftId'])->value('status'));
        $this->assertSame('pending_branch', $asset->fresh()->status);
    }

    public function test_a_confirmed_draft_cannot_be_discarded(): void
    {
        $draft = $this->convert($this->statement())->assertStatus(201)->json();
        $this->acc()->postJson("/api/v1/company/me/asset-drafts/{$draft['draftId']}/confirm")->assertStatus(201);

        $this->acc()->postJson("/api/v1/company/me/asset-drafts/{$draft['draftId']}/discard")
            ->assertStatus(409)->assertJsonPath('error.code', 'DRAFT_ALREADY_CONFIRMED');
    }

    public function test_a_discarded_draft_disappears_from_the_panel(): void
    {
        $draft = $this->convert($this->statement())->assertStatus(201)->json();

        $this->acc()->postJson("/api/v1/company/me/asset-drafts/{$draft['draftId']}/discard")->assertStatus(204);
        $this->acc()->getJson('/api/v1/accountant/asset-drafts')->assertOk()->assertJsonCount(0, 'data');

        $this->acc()->deleteJson("/api/v1/accountant/asset-drafts/{$draft['draftId']}")
            ->assertStatus(409)->assertJsonPath('error.code', 'DRAFT_ALREADY_DISCARDED');
    }

    public function test_confirming_a_draft_carries_the_invoice_snapshot_onto_the_assets(): void
    {
        $draft = $this->convert($this->statement(), ['invoiceIndex' => 0])->assertStatus(201)->json();

        $asset = $this->acc()->postJson("/api/v1/company/me/asset-drafts/{$draft['draftId']}/confirm")
            ->assertStatus(201)->json('createdAssets.0');

        $this->assertSame('INV-1', $asset['invNum']);
        $this->assertSame(10000, $asset['cost']);
        $this->assertSame('pending_branch', $asset['status']);
        $this->assertSame('معدات مطبخ', $asset['categoryLabelAr']);
    }

    // ── T05.7 register list + edit ───────────────────────────────────────────

    public function test_the_register_paginates_and_filters(): void
    {
        $this->acc()->postJson('/api/v1/company/me/assets', [
            'name' => 'ثلاجة كبيرة', 'category' => 'kitchen', 'branchId' => $this->branchA->id,
            'cost' => 100000, 'usefulLifeMonths' => 60, 'custodian' => 'سالم',
        ])->assertStatus(201);
        $this->acc()->postJson('/api/v1/company/me/assets', [
            'name' => 'لابتوب', 'category' => 'tech', 'branchId' => $this->branchB->id,
            'cost' => 500000, 'usefulLifeMonths' => 36,
        ])->assertStatus(201);

        $body = $this->acc()->getJson('/api/v1/company/me/assets?pageSize=1')->assertOk()->json();
        $this->assertCount(1, $body['data']);
        $this->assertSame(2, $body['meta']['total']);
        $this->assertSame(2, $body['meta']['summary']['pendingBranch']);
        $this->assertSame(600000, $body['meta']['summary']['bookValueTotal']);
        // The register renders a branch column — rows must carry the resolved
        // name, not just the id (dashboard-mobile linking FRD: names, not IDs).
        $names = [$this->branchA->id => 'فرع أ', $this->branchB->id => 'فرع ب'];
        $this->assertSame($names[$body['data'][0]['branchId']], $body['data'][0]['branchName']);
        // The register divides `costHalalas` by 100 and prints a bare `cost`
        // verbatim, so the cost column read 100× the book value beside it.
        $this->assertSame($body['data'][0]['cost'], $body['data'][0]['costHalalas']);

        $this->acc()->getJson('/api/v1/company/me/assets?search=ثلاجة')->assertOk()->assertJsonCount(1, 'data');
        $this->acc()->getJson('/api/v1/company/me/assets?category=tech')->assertOk()->assertJsonCount(1, 'data');
        $this->acc()->getJson('/api/v1/company/me/assets?search=سالم')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_r2_invoice_receipt_failure_rolls_back_every_branch_and_allows_exactly_one_retry(): void
    {
        $statement = $this->statement();
        $draftId = $this->convert($statement, [
            'targetBranches' => [$this->branchA->id, $this->branchB->id],
            'qty' => 2,
        ])->assertCreated()->json('draftId');
        $expenseBefore = $statement->fresh()->getRawOriginal();
        $realBridge = app(BridgeAssetToBranchReceipt::class);
        $bridge = \Mockery::mock(BridgeAssetToBranchReceipt::class);
        $receiptAttempts = 0;
        $notifications = 0;
        $bridge->shouldReceive('createPendingReceiptForAsset')->times(8)
            ->andReturnUsing(function (Asset $asset) use (&$receiptAttempts, $realBridge) {
                if (++$receiptAttempts === 4) {
                    throw new \RuntimeException('Synthetic receipt write failure');
                }

                return $realBridge->createPendingReceiptForAsset($asset);
            });
        $bridge->shouldReceive('notifyBranchManager')->andReturnUsing(function () use (&$notifications) {
            $notifications++;
        });
        $this->app->instance(BridgeAssetToBranchReceipt::class, $bridge);

        $url = "/api/v1/accountant/asset-drafts/{$draftId}/confirm";
        $this->acc()->postJson($url)->assertStatus(500);
        $this->assertSame(0, Asset::count());
        $this->assertSame(0, PendingReceipt::count());
        $this->assertSame('draft', AssetDraft::where('draft_id', $draftId)->value('status'));
        $this->assertSame(0, $notifications);

        $this->acc()->postJson($url)->assertCreated()->assertJsonCount(4, 'createdAssets');
        $this->acc()->postJson($url)->assertConflict();
        $this->assertSame(4, Asset::count());
        $this->assertSame(4, PendingReceipt::count());
        $this->assertSame(4, $notifications);
        foreach ([$this->branchA, $this->branchB] as $branch) {
            $this->assertSame(2, PendingReceipt::where('recipient_branch_id', $branch->id)->count());
        }
        $this->assertSame($expenseBefore, $statement->fresh()->getRawOriginal());
    }

    public function test_r2_restricted_register_and_exports_keep_unknown_originals_and_historical_book_value(): void
    {
        $fixtures = [
            'FA-R2-01' => [1234, true, 885, $this->branchA],
            'FA-R2-02' => [8800, false, 640, $this->branchA],
            'FA-R2-03' => [567, null, 220, $this->branchA],
            'FA-R2-04' => [0, true, 0, $this->branchA],
            'FA-R2-05' => [60000, true, 55000, $this->branchB],
        ];
        foreach ($fixtures as $id => [$cost, $documented, $book, $branch]) {
            Asset::create([
                'company_id' => $this->company->id, 'public_id' => $id, 'name' => $id, 'category' => 'kitchen',
                'branch_id' => $branch->id, 'status' => 'pending_branch', 'cost' => $cost,
                'original_value_documented' => $documented, 'book_value' => $book,
            ]);
        }

        $accountant = $this->scopedAccountant($this->branchA);
        $head = $this->scopedAccountant($this->branchA);
        AsabUserRole::where('user_id', $head->id)->update(['role_key' => 'head']);
        CompanyUser::where('user_id', $head->id)->update(['role_key' => 'head']);
        foreach ([$accountant, $head] as $actor) {
            $list = [];
            for ($page = 1; $page <= 2; $page++) {
                $response = $this->actingAs($actor, 'sanctum')->getJson("/api/v1/accountant/assets?search=FA-R2&pageSize=2&page={$page}")
                    ->assertOk()->assertJsonPath('meta.total', 4)
                    ->assertJsonPath('meta.branchReport.0.totalCostHalalas', 1801)
                    ->assertJsonPath('meta.branchReport.0.totalBookHalalas', 1745)
                    ->assertJsonPath('meta.summary.documentedOriginalValueTotalHalalas', 1801)
                    ->assertJsonPath('meta.summary.undocumentedCount', 1);
                foreach ($response->json('data') as $asset) {
                    $list[$asset['publicId']] = $asset;
                }
            }
            $this->assertCount(4, $list);
            $this->assertNull($list['FA-R2-02']['originalValueHalalas']);
            $this->assertNull($list['FA-R2-02']['costHalalas']);
            $this->assertSame(640, $list['FA-R2-02']['bookValueHalalas']);
            $this->assertSame(0, $list['FA-R2-04']['originalValueHalalas']);
            $this->actingAs($actor, 'sanctum')->getJson('/api/v1/accountant/assets?search=FA-R2-02')
                ->assertOk()->assertJsonPath('meta.branchReport.0.totalCostHalalas', null)
                ->assertJsonPath('meta.summary.documentedOriginalValueTotalHalalas', null);

            foreach (['csv', 'xlsx'] as $format) {
                $path = $this->actingAs($actor, 'sanctum')->get("/api/v1/accountant/assets/export?search=FA-R2&format={$format}")
                    ->assertOk()->baseResponse->getFile()->getPathname();
                $workbook = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
                $rows = array_column(array_slice($workbook->getActiveSheet()->toArray(), 1), null, 0);
                $workbook->disconnectWorksheets();
                @unlink($path);
                $this->assertEqualsCanonicalizing(array_keys($list), array_keys($rows));
                $this->assertSame('—', $rows['FA-R2-02'][6]);
                $this->assertSame('—', $rows['FA-R2-02'][8]);
                $this->assertEquals(6.40, $rows['FA-R2-02'][10]);
                $this->assertEquals(0, $rows['FA-R2-04'][6]);
            }
        }
    }

    public function test_filtered_exports_match_the_paged_register_and_documented_value_totals(): void
    {
        for ($i = 0; $i < 45; $i++) {
            $branch = $i % 2 === 0 ? $this->branchA : $this->branchB;
            Asset::create([
                'company_id' => $this->company->id, 'public_id' => 'FA-EXPORT-'.str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                'name' => 'ExportMatch '.$i, 'category' => 'kitchen', 'branch_id' => $branch->id,
                'cost' => 1000 + $i, 'original_value_documented' => true, 'book_value' => 1000 + $i,
                'useful_life_months' => 60, 'case_type' => 'acc_register', 'status' => 'pending_branch', 'purchased_at' => '2026-05-10',
            ]);
        }
        Asset::create(['company_id' => $this->company->id, 'public_id' => 'FA-EXPORT-OTHER', 'name' => 'Different', 'category' => 'tech', 'branch_id' => $this->branchA->id, 'cost' => 90000, 'book_value' => 90000, 'original_value_documented' => true, 'status' => 'pending_branch', 'purchased_at' => '2026-05-10']);

        $allIds = [];
        $page = 1;
        do {
            $body = $this->acc()->getJson('/api/v1/accountant/assets?'.http_build_query([
                'page' => $page, 'pageSize' => 7, 'search' => 'ExportMatch', 'category' => 'kitchen',
                'branchId' => $this->branchA->id, 'status' => 'pending_branch', 'year' => 2026,
            ]))->assertOk()->json();
            $allIds = array_merge($allIds, array_column($body['data'], 'publicId'));
            $report = $body['meta']['branchReport'];
            $this->assertCount(1, $report);
            $this->assertSame(23, $report[0]['count']);
            $page++;
        } while ($page <= $body['meta']['totalPages']);

        $this->assertSame(23, count($allIds));
        $response = $this->acc()->get('/api/v1/company/me/assets/export?'.http_build_query([
            'format' => 'csv', 'search' => 'ExportMatch', 'category' => 'kitchen',
            'branchId' => $this->branchA->id, 'status' => 'pending_branch', 'year' => 2026,
        ]))->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        $rows = array_map('str_getcsv', file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
        $this->assertCount(24, $rows);
        $exportIds = array_column(array_slice($rows, 1), 0);
        $this->assertEqualsCanonicalizing($allIds, $exportIds);
        $exportTotalHalalas = array_sum(array_map(fn ($row) => (int) round((float) $row[6] * 100), array_slice($rows, 1)));
        $this->assertSame(23_506, $exportTotalHalalas);
        $this->assertSame($exportTotalHalalas, array_sum(array_column($report, 'totalCostHalalas')));

        $head = AsabUser::create(['company_id' => $this->company->id, 'name' => 'Export head', 'email' => 'export-head@fa.test', 'password' => 'secret-password', 'status' => 'active']);
        AsabUserRole::create(['user_id' => $head->id, 'role_key' => 'head', 'scope' => 'all']);
        CompanyUser::create(['company_id' => $this->company->id, 'user_id' => $head->id, 'role_key' => 'head', 'status' => 'active']);
        $headIds = [];
        for ($headPage = 1; $headPage <= 4; $headPage++) {
            $headBody = $this->actingAs($head, 'sanctum')->getJson('/api/v1/accountant/assets?'.http_build_query([
                'page' => $headPage, 'pageSize' => 7, 'search' => 'ExportMatch', 'category' => 'kitchen',
                'branchId' => $this->branchA->id, 'status' => 'pending_branch', 'year' => 2026,
            ]))->assertOk()->json();
            $headIds = array_merge($headIds, array_column($headBody['data'], 'publicId'));
            $this->assertSame(23_506, array_sum(array_column($headBody['meta']['branchReport'], 'totalCostHalalas')));
            $this->assertSame(0, array_sum(array_column($headBody['meta']['branchReport'], 'undocumentedCount')));
        }
        $this->assertEqualsCanonicalizing($allIds, $headIds);
        $headExport = $this->actingAs($head, 'sanctum')->get('/api/v1/accountant/assets/export?'.http_build_query([
            'format' => 'csv', 'search' => 'ExportMatch', 'category' => 'kitchen',
            'branchId' => $this->branchA->id, 'status' => 'pending_branch', 'year' => 2026,
        ]))->assertOk();
        $headPath = $headExport->baseResponse->getFile()->getPathname();
        $headRows = array_map('str_getcsv', file($headPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
        $this->assertEqualsCanonicalizing($exportIds, array_column(array_slice($headRows, 1), 0));
        $this->assertSame($exportTotalHalalas, array_sum(array_map(fn ($row) => (int) round((float) $row[6] * 100), array_slice($headRows, 1))));
        @unlink($headPath);

        $headXlsx = $this->actingAs($head, 'sanctum')->get('/api/v1/accountant/assets/export?'.http_build_query([
            'format' => 'xlsx', 'search' => 'ExportMatch', 'category' => 'kitchen',
            'branchId' => $this->branchA->id, 'status' => 'pending_branch', 'year' => 2026,
        ]))->assertOk();
        $xlsxPath = $headXlsx->baseResponse->getFile()->getPathname();
        $xlsx = \PhpOffice\PhpSpreadsheet\IOFactory::load($xlsxPath);
        $xlsxRows = $xlsx->getActiveSheet()->toArray(null, true, true, false);
        $this->assertEqualsCanonicalizing($exportIds, array_column(array_slice($xlsxRows, 1), 0));
        $this->assertSame($exportTotalHalalas, array_sum(array_map(fn ($row) => (int) round((float) $row[6] * 100), array_slice($xlsxRows, 1))));
        $xlsx->disconnectWorksheets();
        @unlink($xlsxPath);
        @unlink($path);
    }

    public function test_asset_create_enforces_the_useful_life_enum_and_removes_depreciation(): void
    {
        $this->acc()->postJson('/api/v1/company/me/assets', [
            'name' => 'فرن', 'category' => 'kitchen', 'branchId' => $this->branchA->id,
            'cost' => 120000, 'usefulLifeMonths' => 13,
        ])->assertStatus(422);

        // usefulLifeMonths is nullable / optional
        $resWithoutLife = $this->acc()->postJson('/api/v1/company/me/assets', [
            'name' => 'فرن بدون عمر', 'category' => 'kitchen', 'branchId' => $this->branchA->id,
            'cost' => 120000,
        ])->assertStatus(201);
        $this->assertSame(60, $resWithoutLife->json('usefulLifeMonths'));
        $this->assertArrayNotHasKey('annualDepreciationHalalas', $resWithoutLife->json());
        $this->assertArrayNotHasKey('monthlyDepreciationHalalas', $resWithoutLife->json());

        $resWithLife = $this->acc()->postJson('/api/v1/company/me/assets', [
            'name' => 'فرن', 'category' => 'kitchen', 'branchId' => $this->branchA->id,
            'cost' => 120000, 'usefulLifeMonths' => 24, 'serial' => 'SN-9', 'purchaseDate' => '2026-01-05',
        ])->assertStatus(201)
            ->assertJsonPath('serial', 'SN-9');
        $this->assertSame(24, $resWithLife->json('usefulLifeMonths'));
        $this->assertArrayNotHasKey('annualDepreciationHalalas', $resWithLife->json());
        $this->assertArrayNotHasKey('monthlyDepreciationHalalas', $resWithLife->json());
    }

    public function test_the_asset_status_enum_is_enforced_and_maintenance_round_trips(): void
    {
        $asset = Asset::create([
            'company_id' => $this->company->id, 'public_id' => 'FA-0001', 'name' => 'فرن',
            'category' => 'kitchen', 'branch_id' => $this->branchA->id, 'cost' => 1000,
            'book_value' => 1000, 'useful_life_months' => 60, 'status' => 'confirmed',
        ]);

        $this->acc()->patchJson("/api/v1/company/me/assets/{$asset->id}", ['status' => 'broken'])->assertStatus(422);

        $this->acc()->patchJson("/api/v1/company/me/assets/{$asset->id}", ['status' => 'maintenance', 'bookValue' => 900])
            ->assertOk()
            ->assertJsonPath('status', 'maintenance')
            ->assertJsonPath('statusLabelAr', 'صيانة')
            ->assertJsonPath('bookValue', 900);
    }

    public function test_generic_asset_patch_cannot_change_custody_or_branch(): void
    {
        $asset = Asset::create([
            'company_id' => $this->company->id, 'public_id' => 'FA-0001', 'name' => 'فرن',
            'category' => 'kitchen', 'branch_id' => $this->branchA->id, 'cost' => 1000,
            'book_value' => 1000, 'useful_life_months' => 60, 'status' => 'active', 'custodian' => 'سالم',
        ]);

        $this->acc()->patchJson("/api/v1/company/me/assets/{$asset->id}", ['custodian' => 'مستخدم آخر'])
            ->assertStatus(422)->assertJsonPath('error.code', 'TRANSFER_REQUIRED');
        $this->acc()->patchJson("/api/v1/company/me/assets/{$asset->id}", ['branchId' => $this->branchB->id])
            ->assertStatus(422)->assertJsonPath('error.code', 'TRANSFER_REQUIRED');

        $this->assertSame('سالم', $asset->fresh()->custodian);
        $this->assertSame($this->branchA->id, $asset->fresh()->branch_id);
    }

    public function test_custody_transfer_uses_employee_ids_persists_history_and_is_idempotent(): void
    {
        $asset = Asset::create([
            'company_id' => $this->company->id,
            'public_id' => 'FA-CUSTODY-1',
            'name' => 'Asset with same-name employees',
            'branch_id' => $this->branchA->id,
            'cost' => 12345,
            'original_value_documented' => true,
            'status' => 'confirmed',
            'custodian' => 'Legacy custodian',
        ]);
        $first = Employee::create([
            'company_id' => $this->company->id, 'branch_id' => $this->branchA->id,
            'emp_number' => 'CUST-01', 'name' => 'Same Name', 'role' => 'staff', 'status' => 'active',
        ]);
        $second = Employee::create([
            'company_id' => $this->company->id, 'branch_id' => $this->branchA->id,
            'emp_number' => 'CUST-02', 'name' => 'Same Name', 'role' => 'staff', 'status' => 'active',
        ]);

        $payload = [
            'fromEmployeeId' => null,
            'employeeId' => $second->id,
            'reason' => 'Shift handover',
            'requestKey' => 'c772dc9e-2bc0-4eb1-8ae2-99cd63b7849a',
        ];
        $this->acc()->postJson("/api/v1/accountant/assets/{$asset->id}/custody-transfer", $payload)
            ->assertCreated()
            ->assertJsonPath('toEmployeeId', $second->id)
            ->assertJsonPath('to', 'Same Name')
            ->assertJsonPath('from', 'Legacy custodian')
            ->assertJsonPath('fromBranchId', $this->branchA->id)
            ->assertJsonPath('toBranchId', $this->branchA->id);

        // A retry with the same command key returns the persisted transfer.
        $this->acc()->postJson("/api/v1/accountant/assets/{$asset->id}/custody-transfer", $payload)->assertCreated();
        $this->assertDatabaseCount('asab_asset_custody_transfers', 1);
        $this->assertSame($second->id, $asset->fresh()->custodian_employee_id);
        $this->assertSame(12345, $asset->fresh()->cost);
        $this->assertSame(1, $asset->timelines()->where('event_type', 'transferred')->count());

        $this->acc()->getJson('/api/v1/accountant/assets')
            ->assertOk()
            ->assertJsonPath('data.0.history.0.toEmployeeId', $second->id)
            ->assertJsonPath('data.0.history.0.fromEmployeeId', null);

        // Same display name does not collapse identities; a stale source UUID conflicts.
        $this->assertNotSame($first->id, $second->id);
        $this->acc()->postJson("/api/v1/accountant/assets/{$asset->id}/custody-transfer", [
            'fromEmployeeId' => null,
            'employeeId' => $first->id,
            'reason' => 'Stale request',
            'requestKey' => 'f772dc9e-2bc0-4eb1-8ae2-99cd63b7849a',
        ])->assertStatus(409)->assertJsonPath('error.code', 'CUSTODY_CHANGED');
    }

    // ── T05.8 per-company public id ──────────────────────────────────────────

    public function test_two_companies_both_register_their_first_asset_as_fa_0001(): void
    {
        $this->acc()->postJson('/api/v1/company/me/assets', [
            'name' => 'أصل', 'category' => 'other', 'branchId' => $this->branchA->id,
            'cost' => 1000, 'usefulLifeMonths' => 60,
        ])->assertStatus(201)->assertJsonPath('publicId', 'FA-0001');

        $other = AsabCompany::create(['name' => 'Other', 'plan' => 'Basic', 'status' => 'active']);
        $otherBranch = Branch::factory()->create(['name' => 'فرع', 'asab_company_id' => $other->id]);
        $otherAcc = AsabUser::create([
            'company_id' => $other->id, 'name' => 'محاسب آخر', 'email' => 'acc@other.test',
            'password' => 'secret-password', 'status' => 'active',
        ]);
        AsabUserRole::create(['user_id' => $otherAcc->id, 'role_key' => 'accountant', 'scope' => 'all']);
        CompanyUser::create([
            'company_id' => $other->id,
            'user_id' => $otherAcc->id,
            'role_key' => 'accountant',
            'status' => 'active',
        ]);

        $this->actingAs($otherAcc, 'sanctum')->postJson('/api/v1/company/me/assets', [
            'name' => 'أصل', 'category' => 'other', 'branchId' => $otherBranch->id,
            'cost' => 1000, 'usefulLifeMonths' => 60,
        ])->assertStatus(201)->assertJsonPath('publicId', 'FA-0001');

        $this->assertSame(2, Asset::withoutGlobalScopes()->where('public_id', 'FA-0001')->count());
    }

    public function test_a_soft_deleted_asset_does_not_free_its_id(): void
    {
        $this->acc()->postJson('/api/v1/company/me/assets', [
            'name' => 'أصل', 'category' => 'other', 'branchId' => $this->branchA->id,
            'cost' => 1000, 'usefulLifeMonths' => 60,
        ])->assertStatus(201);
        Asset::withoutGlobalScopes()->first()->delete();

        $this->acc()->postJson('/api/v1/company/me/assets', [
            'name' => 'أصل ثانٍ', 'category' => 'other', 'branchId' => $this->branchA->id,
            'cost' => 1000, 'usefulLifeMonths' => 60,
        ])->assertStatus(201)->assertJsonPath('publicId', 'FA-0002');
    }

    // ── T05.10 categories ────────────────────────────────────────────────────

    public function test_the_category_lookup_matches_the_srs(): void
    {
        $rows = $this->acc()->getJson('/api/v1/company/me/lookups/asset-categories')->assertOk()->json('data');

        // electrical/smallwares/software carry the client fixed-assets
        // workbook's labels that had no canonical home; 'other' stays last.
        $this->assertSame(
            ['kitchen', 'tech', 'furniture', 'vehicles', 'construction', 'electrical', 'smallwares', 'software', 'other'],
            array_column($rows, 'id'),
        );
        $this->assertSame('تقنية وأجهزة', $rows[1]['name']);
        $this->assertSame('صيانة وإنشاءات', $rows[4]['name']);
    }
}
