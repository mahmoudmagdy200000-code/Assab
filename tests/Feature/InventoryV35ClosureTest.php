<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Employee;
use Modules\Admin\Models\EmployeeMovement;
use Modules\Admin\Models\Operation;
use Modules\Admin\Services\ConsumptionImportService;
use Modules\Admin\Services\MonthlyWeightedCostService;
use Modules\Admin\Services\OperationSequence;
use Modules\Admin\Services\WasteKpiService;
use Modules\Branch\Models\Branch;
use Modules\Inventory\Models\InternalTransferVariance;
use Modules\Inventory\Models\InventoryMonthlyCost;
use Modules\Inventory\Models\InventoryStockMovement;
use Modules\Purchase\Enums\OrderStatus;
use Modules\Purchase\Enums\OrderType;
use Modules\Purchase\Models\BranchInventory;
use Modules\Purchase\Models\BranchItem;
use Modules\Purchase\Models\Item;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Models\PurchaseOrderItem;
use Tests\TestCase;

class InventoryV35ClosureTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $company;

    private AsabBrand $brandA;

    private AsabBrand $brandB;

    private Branch $branchA;

    private Branch $branchB;

    private Branch $branchOtherBrand;

    private AsabUser $accountant;

    private AsabUser $head;

    private AsabUser $ownerA;

    private AsabUser $managerA;

    private AsabUser $managerB;

    private Item $flour;

    private Item $cup;

    private Employee $empA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = AsabCompany::create(['name' => 'ASSAB Test Co', 'plan' => 'Professional', 'status' => 'active']);
        $this->brandA = AsabBrand::create(['company_id' => $this->company->id, 'name' => 'Brand A', 'sub_status' => 'active', 'status' => 'active']);
        $this->brandB = AsabBrand::create(['company_id' => $this->company->id, 'name' => 'Brand B', 'sub_status' => 'active', 'status' => 'active']);

        $this->branchA = Branch::factory()->create(['name' => 'BR-A', 'asab_brand_id' => $this->brandA->id, 'asab_company_id' => $this->company->id]);
        $this->branchB = Branch::factory()->create(['name' => 'BR-B', 'asab_brand_id' => $this->brandA->id, 'asab_company_id' => $this->company->id]);
        $this->branchOtherBrand = Branch::factory()->create(['name' => 'BR-C', 'asab_brand_id' => $this->brandB->id, 'asab_company_id' => $this->company->id]);

        $this->accountant = $this->makeUser('acc@v35.test', 'accountant', null);
        $this->head = $this->makeUser('head@v35.test', 'head', null);
        $this->ownerA = $this->makeUser('ownerA@v35.test', 'brand-owner', $this->brandA->id);
        $this->managerA = $this->makeUser('mgrA@v35.test', 'branch-manager', $this->branchA->id);
        $this->managerB = $this->makeUser('mgrB@v35.test', 'branch-manager', $this->branchB->id);

        $this->flour = Item::create(['name' => 'SKU-FLOUR', 'unit_of_measurement' => 'kg']);
        $this->cup = Item::create(['name' => 'SKU-CUP', 'unit_of_measurement' => 'ea']);

        foreach ([$this->branchA, $this->branchB] as $b) {
            BranchItem::create(['branch_id' => $b->id, 'item_id' => $this->flour->id, 'quantity' => 50, 'unit_price' => 10]);
            BranchInventory::create(['branch_id' => $b->id, 'item_id' => $this->flour->id, 'available_quantity' => 50]);
            BranchItem::create(['branch_id' => $b->id, 'item_id' => $this->cup->id, 'quantity' => 100, 'unit_price' => 2]);
            BranchInventory::create(['branch_id' => $b->id, 'item_id' => $this->cup->id, 'available_quantity' => 100]);
        }

        $this->empA = Employee::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'emp_number' => '2001',
            'name' => 'عامل أ',
            'role' => 'كاشير',
            'status' => 'active',
        ]);
    }

    private function makeUser(string $email, string $roleKey, ?string $scopeId): AsabUser
    {
        $u = AsabUser::create([
            'company_id' => $this->company->id,
            'branch_id' => $roleKey === 'branch-manager' ? $scopeId : null,
            'name' => $email,
            'email' => $email,
            'password' => 'secret-password',
            'status' => 'active',
        ]);
        AsabUserRole::create([
            'user_id' => $u->id,
            'role_key' => $roleKey,
            'scope' => $scopeId ? ($roleKey === 'brand-owner' ? 'brand' : 'branch') : 'all',
            'brand_ids' => $scopeId && $roleKey === 'brand-owner' ? [$scopeId] : null,
            'branch_ids' => $scopeId && $roleKey === 'branch-manager' ? [$scopeId] : null,
        ]);
        CompanyUser::create([
            'company_id' => $this->company->id,
            'user_id' => $u->id,
            'role_key' => $roleKey,
            'status' => 'active',
        ]);

        return $u;
    }

    private function createFinalApprovedInventory(string $branchId, string $date): Operation
    {
        return Operation::create([
            'public_id' => OperationSequence::next('INV'),
            'company_id' => $this->company->id,
            'branch_id' => $branchId,
            'module_key' => 'inventory',
            'amount' => 0,
            'match' => 'exact',
            'origin' => 'mobile',
            'status' => Operation::STATUS_FINAL,
            'operation_date' => $date,
            'payload' => ['countType' => 'daily'],
        ]);
    }

    public function test_g06_monthly_inventory_approval_does_not_satisfy_a_daily_consumption_date(): void
    {
        $date = '2026-11-11';
        Operation::create([
            'public_id' => OperationSequence::next('INV'),
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'module_key' => 'inventory',
            'amount' => 0,
            'match' => 'exact',
            'origin' => 'mobile',
            'status' => Operation::STATUS_FINAL,
            'operation_date' => $date,
            'payload' => ['countType' => 'monthly'],
        ]);

        $service = app(ConsumptionImportService::class);
        $batch = $service->previewParsedRows(
            [['branch_code' => 'BR-A', 'business_date' => $date, 'revision' => 1, 'day_status' => 'COMPLETE', 'includes_waste' => 'FALSE', 'source_ref' => 'g06-monthly-only']],
            [
                ['branch_code' => 'BR-A', 'business_date' => $date, 'item_code' => 'SKU-FLOUR', 'unit_code' => 'KG', 'consumed_qty' => 1, 'included_waste_qty' => 0],
                ['branch_code' => 'BR-A', 'business_date' => $date, 'item_code' => 'SKU-CUP', 'unit_code' => 'EA', 'consumed_qty' => 0, 'included_waste_qty' => 0],
            ],
            'g06-monthly-only.xlsx',
            'g06-monthly-only-hash',
            $this->company->id,
            null,
            $this->accountant,
        );

        try {
            $service->confirm($batch->id, $this->company->id, $this->accountant);
            $this->fail('A final-approved monthly inventory cannot approve a daily consumption date.');
        } catch (\Modules\Admin\Exceptions\AsabException $exception) {
            $this->assertSame('INVENTORY_NOT_FINAL_APPROVED', $exception->errorCode);
            $this->assertSame($date, $exception->details['unapprovedDays'][0]['businessDate']);
        }

        $this->assertSame(0, \Modules\Inventory\Models\ConsumptionDailyCoverage::count());
        $this->assertSame(0, \Modules\Inventory\Models\ConsumptionDailyLine::count());
        $this->assertSame('PREVIEW', $batch->fresh()->status);
    }

    public function test_g06_rejects_mixed_file_with_unapproved_day_without_writing_any_day(): void
    {
        $approvedDate = '2026-11-08';
        $unapprovedDate = '2026-11-09';
        $this->createFinalApprovedInventory($this->branchA->id, $approvedDate);

        $service = app(ConsumptionImportService::class);
        $originalBatch = $service->previewParsedRows(
            [['branch_code' => 'BR-A', 'business_date' => $approvedDate, 'revision' => 1, 'day_status' => 'COMPLETE', 'includes_waste' => 'FALSE', 'source_ref' => 'g06-original']],
            [
                ['branch_code' => 'BR-A', 'business_date' => $approvedDate, 'item_code' => 'SKU-FLOUR', 'unit_code' => 'KG', 'consumed_qty' => 1, 'included_waste_qty' => 0],
                ['branch_code' => 'BR-A', 'business_date' => $approvedDate, 'item_code' => 'SKU-CUP', 'unit_code' => 'EA', 'consumed_qty' => 0, 'included_waste_qty' => 0],
            ],
            'g06-original.xlsx',
            'g06-original-hash',
            $this->company->id,
            null,
            $this->accountant,
        );
        $service->confirm($originalBatch->id, $this->company->id, $this->accountant);

        $mixedBatch = $service->previewParsedRows(
            [
                ['branch_code' => 'BR-A', 'business_date' => $approvedDate, 'revision' => 2, 'day_status' => 'COMPLETE', 'includes_waste' => 'FALSE', 'source_ref' => 'g06-replacement'],
                ['branch_code' => 'BR-A', 'business_date' => $unapprovedDate, 'revision' => 1, 'day_status' => 'COMPLETE', 'includes_waste' => 'FALSE', 'source_ref' => 'g06-unapproved'],
            ],
            [
                ['branch_code' => 'BR-A', 'business_date' => $approvedDate, 'item_code' => 'SKU-FLOUR', 'unit_code' => 'KG', 'consumed_qty' => 2, 'included_waste_qty' => 0],
                ['branch_code' => 'BR-A', 'business_date' => $approvedDate, 'item_code' => 'SKU-CUP', 'unit_code' => 'EA', 'consumed_qty' => 0, 'included_waste_qty' => 0],
                ['branch_code' => 'BR-A', 'business_date' => $unapprovedDate, 'item_code' => 'SKU-FLOUR', 'unit_code' => 'KG', 'consumed_qty' => 3, 'included_waste_qty' => 0],
                ['branch_code' => 'BR-A', 'business_date' => $unapprovedDate, 'item_code' => 'SKU-CUP', 'unit_code' => 'EA', 'consumed_qty' => 0, 'included_waste_qty' => 0],
            ],
            'g06-mixed.xlsx',
            'g06-mixed-hash',
            $this->company->id,
            null,
            $this->accountant,
        );

        $operationCountBeforeReject = Operation::count();
        $branchStockBeforeReject = (float) BranchInventory::where('branch_id', $this->branchA->id)
            ->where('item_id', $this->flour->id)
            ->value('available_quantity');

        try {
            $service->confirm($mixedBatch->id, $this->company->id, $this->accountant);
            $this->fail('A mixed file must be rejected when any included day lacks final inventory approval.');
        } catch (\Modules\Admin\Exceptions\AsabException $exception) {
            $this->assertSame('INVENTORY_NOT_FINAL_APPROVED', $exception->errorCode);
            $this->assertSame([[
                'branchId' => $this->branchA->id,
                'businessDate' => $unapprovedDate,
            ]], $exception->details['unapprovedDays']);
        }

        $this->assertSame(1, \Modules\Inventory\Models\ConsumptionDailyCoverage::count());
        $this->assertSame(2, \Modules\Inventory\Models\ConsumptionDailyLine::count());
        $this->assertSame(1, (int) \Modules\Inventory\Models\ConsumptionDailyCoverage::first()->revision);
        $this->assertSame('CONFIRMED', \Modules\Inventory\Models\ConsumptionDailyCoverage::first()->status);
        $this->assertSame('PREVIEW', $mixedBatch->fresh()->status);
        $this->assertSame($operationCountBeforeReject, Operation::count());
        $this->assertSame($branchStockBeforeReject, (float) BranchInventory::where('branch_id', $this->branchA->id)
            ->where('item_id', $this->flour->id)
            ->value('available_quantity'));
    }

    public function test_g06_confirmation_rejects_a_branch_outside_the_current_assignment(): void
    {
        $date = '2026-11-12';
        $this->createFinalApprovedInventory($this->branchA->id, $date);
        $service = app(ConsumptionImportService::class);
        $batch = $service->previewParsedRows(
            [['branch_code' => 'BR-A', 'business_date' => $date, 'revision' => 1, 'day_status' => 'COMPLETE', 'includes_waste' => 'FALSE', 'source_ref' => 'g06-scope']],
            [
                ['branch_code' => 'BR-A', 'business_date' => $date, 'item_code' => 'SKU-FLOUR', 'unit_code' => 'KG', 'consumed_qty' => 1, 'included_waste_qty' => 0],
                ['branch_code' => 'BR-A', 'business_date' => $date, 'item_code' => 'SKU-CUP', 'unit_code' => 'EA', 'consumed_qty' => 0, 'included_waste_qty' => 0],
            ],
            'g06-scope.xlsx',
            'g06-scope-hash',
            $this->company->id,
            null,
            $this->accountant,
        );

        try {
            $service->confirm($batch->id, $this->company->id, $this->accountant, [$this->branchB->id]);
            $this->fail('The assigned branch filter must be enforced during confirmation.');
        } catch (\Modules\Admin\Exceptions\AsabException $exception) {
            $this->assertSame('IMPORT_BRANCH_FORBIDDEN', $exception->errorCode);
        }

        $this->assertSame(0, \Modules\Inventory\Models\ConsumptionDailyCoverage::count());
        $this->assertSame('PREVIEW', $batch->fresh()->status);
    }

    public function test_g06_confirmation_route_rejects_non_accountant_role_without_writes(): void
    {
        $date = '2026-11-13';
        $this->createFinalApprovedInventory($this->branchA->id, $date);
        $service = app(ConsumptionImportService::class);
        $batch = $service->previewParsedRows(
            [['branch_code' => 'BR-A', 'business_date' => $date, 'revision' => 1, 'day_status' => 'COMPLETE', 'includes_waste' => 'FALSE', 'source_ref' => 'g06-role']],
            [
                ['branch_code' => 'BR-A', 'business_date' => $date, 'item_code' => 'SKU-FLOUR', 'unit_code' => 'KG', 'consumed_qty' => 1, 'included_waste_qty' => 0],
                ['branch_code' => 'BR-A', 'business_date' => $date, 'item_code' => 'SKU-CUP', 'unit_code' => 'EA', 'consumed_qty' => 0, 'included_waste_qty' => 0],
            ],
            'g06-role.xlsx',
            'g06-role-hash',
            $this->company->id,
            null,
            $this->accountant,
        );

        $this->actingAs($this->managerA, 'sanctum')
            ->postJson("/api/v1/accountant/consumption-imports/{$batch->id}/confirm")
            ->assertStatus(403);

        $this->assertSame(0, \Modules\Inventory\Models\ConsumptionDailyCoverage::count());
        $this->assertSame('PREVIEW', $batch->fresh()->status);
    }

    public function test_inv04_transfer_routes_and_variance_closure_enforce_receiver_only_and_idempotency(): void
    {
        // Route ordering fix: no 404 on internal-transfer, no 500 on branches without item_id
        $this->actingAs($this->managerA, 'sanctum')
            ->getJson('/api/v1/purchase/pending/internal-transfer')
            ->assertOk();

        $this->actingAs($this->managerA, 'sanctum')
            ->getJson('/api/v1/purchase/orders/branches')
            ->assertOk();

        // Monthly cost at sender branch (branchB): 12.00 SAR (1200 halalas)
        app(MonthlyWeightedCostService::class)->recalculate(
            $this->company->id,
            $this->branchB->id,
            $this->flour->id,
            now()->format('Y-m'),
            50,
            60000,
            0,
            0,
            0,
            0,
            InventoryMonthlyCost::STATUS_APPROVED,
            $this->accountant->id
        );

        $order = PurchaseOrder::create([
            'order_number' => 'IT-V35-001',
            'order_type' => OrderType::INTERNAL_TRANSFER,
            'branch_id' => $this->branchA->id,
            'from_branch_id' => $this->branchB->id,
            'sourceable_type' => Branch::class,
            'sourceable_id' => $this->branchB->id,
            'requested_by' => $this->managerA->id,
            'status' => OrderStatus::PENDING,
            'total_amount' => 100,
        ]);
        $poItem = PurchaseOrderItem::create([
            'purchase_order_id' => $order->id,
            'item_id' => $this->flour->id,
            'item_name' => 'دقيق',
            'unit_of_measurement' => 'kg',
            'quantity_ordered' => 10,
            'unit_price' => 15, // order price differs from sender cost; sender cost 1200 halalas must win
            'total_price' => 150,
            'status' => 'pending',
        ]);

        // Sender branch approves transfer -> deducts 10 from branchB, opens IN_TRANSIT at 1200 halalas
        $this->actingAs($this->managerB, 'sanctum')
            ->postJson("/api/v1/purchase/pending/{$order->id}/approve-transfer", [
                'action' => 'approve_all',
                'ready_time' => '1_hour',
            ])
            ->assertOk();

        // Receiver branch views internal transfer details (must return 200, never 500)
        $this->actingAs($this->managerA, 'sanctum')
            ->getJson("/api/v1/purchase/pending/internal-transfer/{$order->id}")
            ->assertOk();

        $this->assertEquals(40.0, (float) BranchInventory::where('branch_id', $this->branchB->id)->where('item_id', $this->flour->id)->value('available_quantity'));
        $variance = InternalTransferVariance::where('purchase_order_id', $order->id)->sole();
        $this->assertSame('IN_TRANSIT', $variance->status);
        $this->assertSame(1200, (int) $variance->sender_unit_cost_halalas);
        $this->assertEquals(10.0, (float) $variance->in_transit_qty);

        // Receiver branch receives partial qty = 7 -> 3 remains IN_TRANSIT
        $this->actingAs($this->managerA, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/orders/{$order->id}/receive-internal-transfer", [
                'items' => [['purchase_order_item_id' => $poItem->id, 'quantity_received' => 7]],
            ])->assertCreated();

        $this->assertEquals(57.0, (float) BranchInventory::where('branch_id', $this->branchA->id)->where('item_id', $this->flour->id)->value('available_quantity'));
        $variance->refresh();
        $this->assertSame('IN_TRANSIT', $variance->status);
        $this->assertEquals(3.0, (float) $variance->in_transit_qty);
        $this->assertSame(OrderStatus::VARIANCE, $order->fresh()->status);

        // Sender branch CANNOT close variance (403)
        $this->actingAs($this->managerB, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/orders/{$order->id}/close-transfer-variance", [
                'resolution' => 'returned_to_sender',
                'reason' => 'unauthorized',
            ])->assertStatus(403);

        // Receiving branch manager closes remaining 3 as returned_to_sender
        $this->actingAs($this->managerA, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/orders/{$order->id}/close-transfer-variance", [
                'resolution' => 'returned_to_sender',
                'reason' => 'تمت إعادة 3 كجم للفرع المرسل',
                'idempotency_key' => 'close-v35-1',
            ])->assertOk()
            ->assertJsonPath('data.order_status', 'closed');

        $this->assertEquals(43.0, (float) BranchInventory::where('branch_id', $this->branchB->id)->where('item_id', $this->flour->id)->value('available_quantity'));
        $this->assertSame('CLOSED', $variance->fresh()->status);

        // Re-closing returns 409 NO_OPEN_TRANSFER_VARIANCE (idempotent, no double stock restore)
        $this->actingAs($this->managerA, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/orders/{$order->id}/close-transfer-variance", [
                'resolution' => 'returned_to_sender',
            ])->assertStatus(409);
    }

    public function test_xt28_dispatches_ten_at_sender_cost_when_available_stock_timestamp_is_missing(): void
    {
        BranchInventory::where('branch_id', $this->branchB->id)->where('item_id', $this->flour->id)
            ->update(['available_quantity' => 10, 'last_inventory_update' => null]);
        BranchItem::where('branch_id', $this->branchB->id)->where('item_id', $this->flour->id)
            ->update(['quantity' => 10]);

        app(MonthlyWeightedCostService::class)->recalculate(
            $this->company->id,
            $this->branchB->id,
            $this->flour->id,
            '2026-11',
            10,
            12000,
            0,
            0,
            0,
            0,
            InventoryMonthlyCost::STATUS_APPROVED,
            $this->accountant->id
        );

        $order = PurchaseOrder::create([
            'order_number' => 'IT-XT28-'.strtoupper(\Illuminate\Support\Str::random(8)),
            'order_type' => OrderType::INTERNAL_TRANSFER,
            'branch_id' => $this->branchA->id,
            'from_branch_id' => $this->branchB->id,
            'sourceable_type' => Branch::class,
            'sourceable_id' => $this->branchB->id,
            'requested_by' => $this->managerA->id,
            'status' => OrderStatus::PENDING,
            'total_amount' => 150,
        ]);
        $line = PurchaseOrderItem::create([
            'purchase_order_id' => $order->id,
            'item_id' => $this->flour->id,
            'item_name' => 'دقيق',
            'unit_of_measurement' => 'kg',
            'quantity_ordered' => 10,
            'quantity_confirmed' => 10,
            'unit_price' => 15,
            'total_price' => 150,
            'status' => 'pending',
        ]);

        // Null inventory timestamp must not suppress the candidate; XT28 availability is 10.
        $this->assertNull(BranchInventory::where('branch_id', $this->branchB->id)->where('item_id', $this->flour->id)->value('last_inventory_update'));
        $this->assertEquals(10.0, (float) BranchInventory::where('branch_id', $this->branchB->id)->where('item_id', $this->flour->id)->value('available_quantity'));

        $this->actingAs($this->managerB, 'sanctum')
            ->postJson("/api/v1/purchase/pending/{$order->id}/approve-transfer", [
                'action' => 'approve_all',
                'ready_time' => '1_hour',
            ])->assertOk();

        $movement = InventoryStockMovement::where('source_type', 'purchase_order')
            ->where('source_id', $order->id)->where('movement_type', 'transfer_out')->sole();
        $variance = InternalTransferVariance::where('purchase_order_item_id', $line->id)->sole();
        $this->assertSame(1200, (int) $variance->sender_unit_cost_halalas);
        $this->assertEquals(10.0, (float) $variance->in_transit_qty);
        $this->assertSame(-10.0, (float) $movement->qty_delta);
        $this->assertSame(1200, (int) $movement->unit_cost_halalas);
        $this->assertSame(12000, (int) $movement->total_cost_halalas);
        $this->assertEquals(0.0, (float) BranchInventory::where('branch_id', $this->branchB->id)->where('item_id', $this->flour->id)->value('available_quantity'));

        // Replaying the approval cannot create a second stock effect.
        app(\Modules\Purchase\Services\PurchaseOrderService::class)->dispatchInternalTransferStock($order->fresh(['items', 'branch']));
        $this->assertSame(1, InventoryStockMovement::where('source_type', 'purchase_order')
            ->where('source_id', $order->id)->where('movement_type', 'transfer_out')->count());
    }

    public function test_xt21_daily_fractional_9_5_final_approval_posts_one_stock_effect(): void
    {
        BranchInventory::where('branch_id', $this->branchA->id)->where('item_id', $this->flour->id)->update(['available_quantity' => 0]);
        BranchItem::where('branch_id', $this->branchA->id)->where('item_id', $this->flour->id)->update(['quantity' => 0]);
        $operation = Operation::create([
            'public_id' => OperationSequence::next('INV'),
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'module_key' => 'inventory',
            'amount' => 0,
            'match' => 'exact',
            'origin' => 'mobile',
            'status' => Operation::STATUS_PENDING,
            'operation_date' => '2026-11-13',
            'payload' => [
                'countType' => 'daily',
                'items' => [[
                    'itemId' => $this->flour->id,
                    'name' => 'دقيق',
                    'opening' => 0,
                    'received' => 0,
                    'consumed' => 0,
                    'transfers' => 0,
                    'actualQty' => 9.5,
                    'unitPriceHalalas' => 2000,
                ]],
            ],
        ]);

        $this->actingAs($this->accountant, 'sanctum')
            ->postJson("/api/v1/company/me/operations/{$operation->id}/approve")->assertOk();
        $this->actingAs($this->head, 'sanctum')
            ->postJson("/api/v1/company/me/operations/{$operation->id}/final-approve")->assertOk();

        $this->assertEquals(9.5, (float) BranchInventory::where('branch_id', $this->branchA->id)->where('item_id', $this->flour->id)->value('available_quantity'));
        $this->assertSame(1, InventoryStockMovement::where('operation_id', $operation->id)->where('movement_type', 'stocktake_adjustment')->count());

        $this->actingAs($this->head, 'sanctum')
            ->postJson("/api/v1/company/me/operations/{$operation->id}/final-approve")->assertStatus(409);
        $this->assertEquals(9.5, (float) BranchInventory::where('branch_id', $this->branchA->id)->where('item_id', $this->flour->id)->value('available_quantity'));
        $this->assertSame(1, InventoryStockMovement::where('operation_id', $operation->id)->where('movement_type', 'stocktake_adjustment')->count());
    }

    public function test_g01_internal_transfer_rejects_invalid_per_line_receipts_without_side_effects(): void
    {
        $cases = ['missing', 'duplicate', 'foreign', 'negative', 'over_remaining', 'precision'];
        foreach ($cases as $case) {
            [$order, $lines] = $this->createG01TransferFixture($case);
            $valid = [
                ['purchase_order_item_id' => $lines[0]->id, 'quantity_received' => 7],
                ['purchase_order_item_id' => $lines[1]->id, 'quantity_received' => 8],
            ];
            $items = match ($case) {
                'missing' => [$valid[0]],
                'duplicate' => [$valid[0], $valid[0]],
                'foreign' => [
                    ['purchase_order_item_id' => (string) \Illuminate\Support\Str::uuid(), 'quantity_received' => 7],
                    $valid[1],
                ],
                'negative' => [
                    ['purchase_order_item_id' => $lines[0]->id, 'quantity_received' => -1],
                    $valid[1],
                ],
                'over_remaining' => [
                    ['purchase_order_item_id' => $lines[0]->id, 'quantity_received' => 10.001],
                    $valid[1],
                ],
                'precision' => [
                    ['purchase_order_item_id' => $lines[0]->id, 'quantity_received' => '1.2345'],
                    $valid[1],
                ],
            };
            $receiptCount = \Modules\Purchase\Models\GoodsReceipt::count();
            $movementCount = InventoryStockMovement::count();
            $flourStock = (float) BranchInventory::where('branch_id', $this->branchA->id)
                ->where('item_id', $this->flour->id)->value('available_quantity');

            $this->actingAs($this->managerA, 'sanctum')
                ->postJson("/api/v1/purchase/receiving/orders/{$order->id}/receive-internal-transfer", ['items' => $items])
                ->assertStatus(422);

            $this->assertSame($receiptCount, \Modules\Purchase\Models\GoodsReceipt::count(), "{$case} created a receipt");
            $this->assertSame($movementCount, InventoryStockMovement::count(), "{$case} created stock movements");
            $this->assertEquals($flourStock, (float) BranchInventory::where('branch_id', $this->branchA->id)
                ->where('item_id', $this->flour->id)->value('available_quantity'), "{$case} changed branch stock");
            $this->assertSame('IN_TRANSIT', InternalTransferVariance::where('purchase_order_item_id', $lines[0]->id)->value('status'));
        }
    }

    public function test_g01_internal_transfer_partial_full_receipt_and_same_key_retry_are_idempotent(): void
    {
        [$order, $lines] = $this->createG01TransferFixture('partial-full');
        $partial = [
            ['purchase_order_item_id' => $lines[0]->id, 'quantity_received' => 7],
            ['purchase_order_item_id' => $lines[1]->id, 'quantity_received' => 8],
        ];

        $retryKey = 'g01-partial-retry-'.\Illuminate\Support\Str::random(12);
        $retryPayload = ['items' => $partial, 'idempotency_key' => $retryKey];
        $retryFirst = $this->actingAs($this->managerA, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/orders/{$order->id}/receive-internal-transfer", $retryPayload)
            ->assertCreated();
        $receiptId = $retryFirst->json('data.id');
        $this->assertNotEmpty($receiptId);
        $this->assertEquals(3.0, (float) InternalTransferVariance::where('purchase_order_item_id', $lines[0]->id)->value('in_transit_qty'));
        $this->assertEquals(2.0, (float) InternalTransferVariance::where('purchase_order_item_id', $lines[1]->id)->value('in_transit_qty'));
        $this->assertEquals(57.0, (float) BranchInventory::where('branch_id', $this->branchA->id)->where('item_id', $this->flour->id)->value('available_quantity'));
        $this->assertEquals(108.0, (float) BranchInventory::where('branch_id', $this->branchA->id)->where('item_id', $this->cup->id)->value('available_quantity'));

        // Simulate a lost response: retry exactly the same intent and idempotency key.
        $receiptCount = \Modules\Purchase\Models\GoodsReceipt::count();
        $movementCount = InventoryStockMovement::count();
        $retryAgain = $this->actingAs($this->managerA, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/orders/{$order->id}/receive-internal-transfer", $retryPayload)
            ->assertCreated();
        $this->assertSame($receiptId, $retryAgain->json('data.id'));
        $this->assertSame($receiptCount, \Modules\Purchase\Models\GoodsReceipt::count());
        $this->assertSame($movementCount, InventoryStockMovement::count());

        // A different key does not authorize repeating already-received quantities.
        $this->actingAs($this->managerA, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/orders/{$order->id}/receive-internal-transfer", [
                'items' => $partial,
                'idempotency_key' => 'g01-duplicate-intent-'.\Illuminate\Support\Str::random(8),
            ])
            ->assertStatus(422);
        $this->assertSame($receiptCount, \Modules\Purchase\Models\GoodsReceipt::count());
        $this->assertSame($movementCount, InventoryStockMovement::count());
        $full = [
            ['purchase_order_item_id' => $lines[0]->id, 'quantity_received' => 3],
            ['purchase_order_item_id' => $lines[1]->id, 'quantity_received' => 2],
        ];
        $finalKey = 'g01-final-'.\Illuminate\Support\Str::random(12);
        $this->actingAs($this->managerA, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/orders/{$order->id}/receive-internal-transfer", [
                'items' => $full,
                'idempotency_key' => $finalKey,
            ])
            ->assertCreated();
        $finalReceiptCount = \Modules\Purchase\Models\GoodsReceipt::count();
        $finalMovementCount = InventoryStockMovement::count();
        $this->actingAs($this->managerA, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/orders/{$order->id}/receive-internal-transfer", [
                'items' => $full,
                'idempotency_key' => $finalKey,
            ])
            ->assertCreated();
        $this->assertSame($finalReceiptCount, \Modules\Purchase\Models\GoodsReceipt::count());
        $this->assertSame($finalMovementCount, InventoryStockMovement::count());
        $this->assertSame(OrderStatus::CLOSED, $order->fresh()->status);
        $this->assertSame('CLOSED', InternalTransferVariance::where('purchase_order_item_id', $lines[0]->id)->value('status'));
        $this->assertSame('CLOSED', InternalTransferVariance::where('purchase_order_item_id', $lines[1]->id)->value('status'));
        $this->assertEquals(10.0, (float) InternalTransferVariance::where('purchase_order_item_id', $lines[0]->id)->value('received_qty'));
        $this->assertEquals(10.0, (float) InternalTransferVariance::where('purchase_order_item_id', $lines[1]->id)->value('received_qty'));
        $this->assertEquals(60.0, (float) BranchInventory::where('branch_id', $this->branchA->id)->where('item_id', $this->flour->id)->value('available_quantity'));
        $this->assertEquals(110.0, (float) BranchInventory::where('branch_id', $this->branchA->id)->where('item_id', $this->cup->id)->value('available_quantity'));

    }

    public function test_g01_internal_transfer_does_not_reopen_a_line_received_in_an_earlier_receipt(): void
    {
        [$order, $lines] = $this->createG01TransferFixtureWithoutVariance('corrective-r01');
        $this->assertSame(0, InternalTransferVariance::where('purchase_order_id', $order->id)->count());

        $this->actingAs($this->managerA, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/orders/{$order->id}/receive-internal-transfer", [
                'items' => [
                    ['purchase_order_item_id' => $lines[0]->id, 'quantity_received' => 10],
                    ['purchase_order_item_id' => $lines[1]->id, 'quantity_received' => 8],
                ],
                'idempotency_key' => 'corrective-r01-first-'.\Illuminate\Support\Str::random(8),
            ])->assertCreated();

        $this->assertSame(0, InternalTransferVariance::where('purchase_order_item_id', $lines[0]->id)->count());

        $this->actingAs($this->managerA, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/orders/{$order->id}/receive-internal-transfer", [
                'items' => [
                    ['purchase_order_item_id' => $lines[0]->id, 'quantity_received' => 0],
                    ['purchase_order_item_id' => $lines[1]->id, 'quantity_received' => 2],
                ],
                'idempotency_key' => 'corrective-r01-rest-'.\Illuminate\Support\Str::random(8),
            ])->assertCreated();

        $order->refresh();
        $this->assertSame(OrderStatus::CLOSED, $order->status);
        $this->assertSame(0, InternalTransferVariance::where('purchase_order_item_id', $lines[0]->id)->count());
        $this->assertDatabaseHas('internal_transfer_variances', [
            'purchase_order_item_id' => $lines[1]->id,
            'received_qty' => 10,
            'in_transit_qty' => 0,
            'status' => 'CLOSED',
        ]);
        $this->assertSame(2, \Modules\Purchase\Models\GoodsReceipt::where('purchase_order_id', $order->id)->count());
        $this->assertEquals(10.0, (float) \Modules\Purchase\Models\GoodsReceiptItem::where('purchase_order_item_id', $lines[0]->id)->sum('quantity_received'));
        $this->assertEquals(10.0, (float) \Modules\Purchase\Models\GoodsReceiptItem::where('purchase_order_item_id', $lines[1]->id)->sum('quantity_received'));
        $this->assertEquals(60.0, (float) BranchInventory::where('branch_id', $this->branchA->id)->where('item_id', $this->flour->id)->value('available_quantity'));
        $this->assertEquals(110.0, (float) BranchInventory::where('branch_id', $this->branchA->id)->where('item_id', $this->cup->id)->value('available_quantity'));
        $this->assertEquals(10.0, (float) InventoryStockMovement::where('branch_id', $this->branchA->id)->where('item_id', $this->flour->id)->where('movement_type', 'transfer_in')->sum('qty_delta'));
        $this->assertEquals(10.0, (float) InventoryStockMovement::where('branch_id', $this->branchA->id)->where('item_id', $this->cup->id)->where('movement_type', 'transfer_in')->sum('qty_delta'));
        $this->assertSame(30000, (int) InventoryStockMovement::where('branch_id', $this->branchA->id)->where('movement_type', 'transfer_in')->sum('total_cost_halalas'));
    }

    public function test_g01_zero_quantity_transfer_receipt_replay_returns_the_original_receipt(): void
    {
        [$order, $lines] = $this->createG01TransferFixture('corrective-r02');
        $key = '0';
        $payload = [
            'items' => [
                ['purchase_order_item_id' => $lines[0]->id, 'quantity_received' => 0],
                ['purchase_order_item_id' => $lines[1]->id, 'quantity_received' => 0],
            ],
            'idempotency_key' => $key,
        ];

        $first = $this->actingAs($this->managerA, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/orders/{$order->id}/receive-internal-transfer", $payload)
            ->assertCreated();
        $receiptId = $first->json('data.id');
        $receiptCount = \Modules\Purchase\Models\GoodsReceipt::where('purchase_order_id', $order->id)->count();
        $movementCount = InventoryStockMovement::where('movement_type', 'transfer_in')->count();

        $retry = $this->actingAs($this->managerA, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/orders/{$order->id}/receive-internal-transfer", $payload)
            ->assertCreated();

        $this->assertSame($receiptId, $retry->json('data.id'));
        $this->assertSame(1, $receiptCount);
        $this->assertSame($receiptCount, \Modules\Purchase\Models\GoodsReceipt::where('purchase_order_id', $order->id)->count());
        $this->assertSame(0, $movementCount);
        $this->assertSame($movementCount, InventoryStockMovement::where('movement_type', 'transfer_in')->count());
        $this->assertSame(hash('sha256', $order->id."\0".$key), \Modules\Purchase\Models\GoodsReceipt::whereKey($receiptId)->value('internal_transfer_idempotency_key'));
        $this->assertSame(2, \Modules\Purchase\Models\GoodsReceiptItem::where('goods_receipt_id', $receiptId)->count());
        $this->assertSame(0.0, (float) \Modules\Purchase\Models\GoodsReceiptItem::where('goods_receipt_id', $receiptId)->sum('quantity_received'));
        $this->assertSame(2, InternalTransferVariance::where('purchase_order_id', $order->id)->where('status', 'IN_TRANSIT')->count());
    }

    public function test_g01_transfer_receipt_keeps_zero_distinct_from_missing_and_rejects_sender(): void
    {
        [$order, $lines] = $this->createG01TransferFixture('zero');
        $receiptCountBeforeUnauthorized = \Modules\Purchase\Models\GoodsReceipt::count();
        $movementCountBeforeUnauthorized = InventoryStockMovement::count();
        $beforeStock = (float) BranchInventory::where('branch_id', $this->branchA->id)
            ->where('item_id', $this->flour->id)->value('available_quantity');

        $this->actingAs($this->managerB, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/orders/{$order->id}/receive-internal-transfer", [
                'items' => [
                    ['purchase_order_item_id' => $lines[0]->id, 'quantity_received' => 0],
                    ['purchase_order_item_id' => $lines[1]->id, 'quantity_received' => 10],
                ],
            ])
            ->assertStatus(403);
        $this->assertSame($receiptCountBeforeUnauthorized, \Modules\Purchase\Models\GoodsReceipt::count());
        $this->assertSame($movementCountBeforeUnauthorized, InventoryStockMovement::count());

        $response = $this->actingAs($this->managerA, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/orders/{$order->id}/receive-internal-transfer", [
                'items' => [
                    ['purchase_order_item_id' => $lines[0]->id, 'quantity_received' => 0],
                    ['purchase_order_item_id' => $lines[1]->id, 'quantity_received' => 10],
                ],
            ])
            ->assertCreated();

        $receiptId = $response->json('data.id');
        $this->assertDatabaseHas('goods_receipt_items', [
            'goods_receipt_id' => $receiptId,
            'purchase_order_item_id' => $lines[0]->id,
            'quantity_received' => 0,
        ]);
        $this->assertEquals($beforeStock, (float) BranchInventory::where('branch_id', $this->branchA->id)
            ->where('item_id', $this->flour->id)->value('available_quantity'));
    }
    public function test_waste_kpi_consumption_import_template_and_monthly_cost_gate(): void
    {
        $templatePath = base_path('tests/Fixtures/06-CONSUMPTION-TEMPLATE.xlsx');
        $this->assertFileExists($templatePath);

        $tmpCopy = sys_get_temp_dir().'/consumption_test_'.uniqid().'.xlsx';
        copy($templatePath, $tmpCopy);
        $upload = new UploadedFile($tmpCopy, '06-CONSUMPTION-TEMPLATE.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $previewRes = $this->actingAs($this->accountant, 'sanctum')
            ->post('/api/v1/accountant/consumption-imports/preview', ['file' => $upload], ['Accept' => 'application/json'])
            ->assertOk();
        $this->assertSame('PREVIEW', $previewRes->json('status'), json_encode($previewRes->json('validation_errors'), JSON_UNESCAPED_UNICODE));

        $batchId = $previewRes->json('id');

        $this->createFinalApprovedInventory($this->branchA->id, '2026-11-01');
        $this->createFinalApprovedInventory($this->branchA->id, '2026-11-02');
        $this->createFinalApprovedInventory($this->branchA->id, '2026-11-03');

        $this->actingAs($this->accountant, 'sanctum')
            ->postJson("/api/v1/accountant/consumption-imports/{$batchId}/confirm")
            ->assertOk()
            ->assertJsonPath('status', 'CONFIRMED');

        // Before monthly cost approval -> KPI must be unavailable
        $kpiBefore = $this->actingAs($this->accountant, 'sanctum')
            ->getJson("/api/v1/accountant/waste/kpi-references?branchId={$this->branchA->id}&dateFrom=2026-11-01&dateTo=2026-11-02")
            ->assertOk();
        $this->assertFalse($kpiBefore->json('branches.0.available'));

        // Approve monthly cost for both items in 2026-11
        foreach ([$this->flour->id => 1000, $this->cup->id => 200] as $itemId => $unitCostHalalas) {
            app(MonthlyWeightedCostService::class)->recalculate(
                $this->company->id,
                $this->branchA->id,
                $itemId,
                '2026-11',
                10,
                10 * $unitCostHalalas,
                0,
                0,
                0,
                0,
                InventoryMonthlyCost::STATUS_APPROVED,
                $this->accountant->id
            );
        }

        // Record a final-approved waste_out movement posted on 2026-11-01
        InventoryStockMovement::create([
            'idempotency_key' => 'kpi-waste-1',
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'item_id' => $this->flour->id,
            'movement_type' => 'waste_out',
            'qty_delta' => -2.0,
            'unit_cost_halalas' => 1000,
            'total_cost_halalas' => 2000,
            'source_type' => 'waste',
            'posted_at' => '2026-11-01 14:00:00',
            'created_by_id' => $this->head->id,
        ]);

        $kpiAfter = $this->actingAs($this->accountant, 'sanctum')
            ->getJson("/api/v1/accountant/waste/kpi-references?branchId={$this->branchA->id}&dateFrom=2026-11-01&dateTo=2026-11-02")
            ->assertOk();

        $this->assertTrue($kpiAfter->json('branches.0.available'));
        $this->assertSame(2000, $kpiAfter->json('branches.0.finalWasteCostHalalas'));
        $this->assertGreaterThan(0, $kpiAfter->json('branches.0.normalConsumptionCostHalalas'));
        $this->assertNotNull($kpiAfter->json('branches.0.wasteRatePct'));

        @unlink($tmpCopy);
    }

    public function test_rbac01_brand_owner_isolated_from_other_brand_branches(): void
    {
        $this->actingAs($this->ownerA, 'sanctum')
            ->getJson("/api/v1/brand-owner/inventory/daily-requests?branch_id={$this->branchOtherBrand->id}")
            ->assertStatus(403);
    }

    public function test_inv02a_and_inv02d_weighted_cost_and_consumption_revision_rules(): void
    {
        $costSvc = app(MonthlyWeightedCostService::class);
        // Opening 10kg @ 20 SAR + Purchases 10kg @ 30 SAR = 500 SAR / 20kg = 25 SAR (2500 halalas)
        $cost = $costSvc->recalculate(
            $this->company->id,
            $this->branchA->id,
            $this->flour->id,
            '2026-10',
            10.0,
            20000,
            10.0,
            30000,
            0.0,
            0,
            InventoryMonthlyCost::STATUS_APPROVED,
            $this->accountant->id
        );
        $this->assertSame(2500, (int) $cost->unit_cost_halalas);

        // Next month with zero purchases keeps opening unit cost (2500 halalas)
        $nextMonth = $costSvc->recalculate(
            $this->company->id,
            $this->branchA->id,
            $this->flour->id,
            '2026-11',
            5.0,
            12500,
            0.0,
            0
        );
        $this->assertSame(2500, (int) $nextMonth->unit_cost_halalas);
        $this->assertSame(InventoryMonthlyCost::STATUS_PROVISIONAL, $nextMonth->status);

        // INV-02D: revision & content_hash rules
        $impSvc = app(ConsumptionImportService::class);
        $this->createFinalApprovedInventory($this->branchA->id, '2026-10-05');
        $cov1 = [[
            'branch_code' => 'BR-A',
            'business_date' => '2026-10-05',
            'revision' => 1,
            'day_status' => 'COMPLETE',
            'includes_waste' => 'TRUE',
            'source_ref' => 'pos-1',
        ]];
        $cons1 = [
            ['branch_code' => 'BR-A', 'business_date' => '2026-10-05', 'item_code' => 'SKU-FLOUR', 'unit_code' => 'KG', 'consumed_qty' => 4, 'included_waste_qty' => 0],
            ['branch_code' => 'BR-A', 'business_date' => '2026-10-05', 'item_code' => 'SKU-CUP', 'unit_code' => 'EA', 'consumed_qty' => 0, 'included_waste_qty' => 0],
        ];

        $b1 = $impSvc->previewParsedRows($cov1, $cons1, 'r1.xlsx', 'h1', $this->company->id, null, $this->accountant);
        $this->assertSame('PREVIEW', $b1->status);
        $this->actingAs($this->accountant, 'sanctum')->postJson("/api/v1/accountant/consumption-imports/{$b1->id}/confirm")->assertOk();

        // Idempotent replay of exact same rev=1 & content
        $b1Replay = $impSvc->previewParsedRows($cov1, $cons1, 'r1.xlsx', 'h1', $this->company->id, null, $this->accountant);
        $this->actingAs($this->accountant, 'sanctum')->postJson("/api/v1/accountant/consumption-imports/{$b1Replay->id}/confirm")->assertOk();

        // Same rev=1 with modified qty -> 409 Conflict
        $cons1Modified = [
            ['branch_code' => 'BR-A', 'business_date' => '2026-10-05', 'item_code' => 'SKU-FLOUR', 'unit_code' => 'KG', 'consumed_qty' => 9, 'included_waste_qty' => 0],
            ['branch_code' => 'BR-A', 'business_date' => '2026-10-05', 'item_code' => 'SKU-CUP', 'unit_code' => 'EA', 'consumed_qty' => 0, 'included_waste_qty' => 0],
        ];
        $b1Conflict = $impSvc->previewParsedRows($cov1, $cons1Modified, 'r1c.xlsx', 'h1c', $this->company->id, null, $this->accountant);
        $this->actingAs($this->accountant, 'sanctum')->postJson("/api/v1/accountant/consumption-imports/{$b1Conflict->id}/confirm")->assertStatus(409);

        // Valid rev=2 supersedes rev=1 cleanly
        $cov2 = $cov1;
        $cov2[0]['revision'] = 2;
        $b2 = $impSvc->previewParsedRows($cov2, $cons1Modified, 'r2.xlsx', 'h2', $this->company->id, null, $this->accountant);
        $this->actingAs($this->accountant, 'sanctum')->postJson("/api/v1/accountant/consumption-imports/{$b2->id}/confirm")->assertOk();
    }

    public function test_inv03c_late_receipt_standing_variance_and_3rd_branch_forbidden(): void
    {
        $thirdBranch = Branch::factory()->create(['name' => 'BR-3', 'asab_brand_id' => $this->brandA->id, 'asab_company_id' => $this->company->id]);
        $mgr3 = $this->makeUser('mgr3@v35.test', 'branch-manager', $thirdBranch->id);

        foreach (['late_receipt', 'standing_variance'] as $idx => $resolution) {
            $order = PurchaseOrder::create([
                'order_number' => 'IT-V35-RES-'.$idx,
                'order_type' => OrderType::INTERNAL_TRANSFER,
                'branch_id' => $this->branchA->id,
                'from_branch_id' => $this->branchB->id,
                'sourceable_type' => Branch::class,
                'sourceable_id' => $this->branchB->id,
                'requested_by' => $this->managerA->id,
                'status' => OrderStatus::PENDING,
                'total_amount' => 250,
            ]);
            $poItem = PurchaseOrderItem::create([
                'purchase_order_id' => $order->id,
                'item_id' => $this->flour->id,
                'item_name' => 'SKU-FLOUR',
                'unit_of_measurement' => 'kg',
                'quantity_ordered' => 10,
                'unit_price' => 25,
                'total_price' => 250,
                'status' => 'pending',
            ]);

            $this->actingAs($this->managerB, 'sanctum')
                ->postJson("/api/v1/purchase/pending/{$order->id}/approve-transfer", ['action' => 'approve_all', 'ready_time' => '1_hour'])
                ->assertOk();

            $this->actingAs($this->managerA, 'sanctum')
                ->postJson("/api/v1/purchase/receiving/orders/{$order->id}/receive-internal-transfer", [
                    'items' => [['purchase_order_item_id' => $poItem->id, 'quantity_received' => 8]],
                ])->assertCreated();

            // 3rd branch manager MUST be rejected 403
            $this->actingAs($mgr3, 'sanctum')
                ->postJson("/api/v1/purchase/receiving/orders/{$order->id}/close-transfer-variance", ['resolution' => $resolution])
                ->assertStatus(403);

            $beforeA = (float) BranchInventory::where('branch_id', $this->branchA->id)->where('item_id', $this->flour->id)->value('available_quantity');
            $res = $this->actingAs($this->managerA, 'sanctum')
                ->postJson("/api/v1/purchase/receiving/orders/{$order->id}/close-transfer-variance", [
                    'resolution' => $resolution,
                    'reason' => 'حسم فرق '.$resolution,
                    'evidence_path' => 'evidence/'.$resolution.'.jpg',
                    'idempotency_key' => 'idem-'.$resolution,
                ])->assertOk();

            $afterA = (float) BranchInventory::where('branch_id', $this->branchA->id)->where('item_id', $this->flour->id)->value('available_quantity');
            if ($resolution === 'late_receipt') {
                $this->assertEquals($beforeA + 2.0, $afterA);
            } else {
                $this->assertEquals($beforeA, $afterA);
                $this->assertDatabaseHas('internal_transfer_variances', [
                    'purchase_order_id' => $order->id,
                    'resolution' => 'standing_variance',
                    'status' => 'CLOSED',
                    'variance_qty' => 2,
                ]);
            }

            // Replaying with the exact same idempotency_key returns idempotent_replay without double-effect
            $this->actingAs($this->managerA, 'sanctum')
                ->postJson("/api/v1/purchase/receiving/orders/{$order->id}/close-transfer-variance", [
                    'resolution' => $resolution,
                    'idempotency_key' => 'idem-'.$resolution,
                ])->assertOk()->assertJsonPath('data.idempotent_replay', true);
            $this->assertEquals($afterA, (float) BranchInventory::where('branch_id', $this->branchA->id)->where('item_id', $this->flour->id)->value('available_quantity'));
        }
    }

    public function test_inv04a_inv04b_and_waste01cd_lifecycle_and_kpi_edge_cases(): void
    {
        // INV-04A: monthly compare (-30% vs missing prior month -> comparisonAvailable=false)
        Operation::create([
            'public_id' => OperationSequence::next('INV'),
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'module_key' => 'inventory',
            'source_module' => 'monthly_inventory',
            'amount' => 0,
            'match' => 'exact',
            'origin' => 'mobile',
            'status' => Operation::STATUS_FINAL,
            'operation_date' => now()->subMonth(),
            'payload' => ['countType' => 'monthly', 'items' => [['itemId' => $this->flour->id, 'name' => 'SKU-FLOUR', 'actualQty' => 10]]],
        ]);
        $currMonthly = Operation::create([
            'public_id' => OperationSequence::next('INV'),
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'module_key' => 'inventory',
            'source_module' => 'monthly_inventory',
            'amount' => 0,
            'match' => 'exact',
            'origin' => 'mobile',
            'status' => Operation::STATUS_PENDING,
            'operation_date' => now(),
            'payload' => ['countType' => 'monthly', 'revision' => 1, 'items' => [
                ['itemId' => $this->flour->id, 'name' => 'SKU-FLOUR', 'actualQty' => 7],
                ['itemId' => $this->cup->id, 'name' => 'SKU-CUP', 'actualQty' => 20],
            ]],
        ]);

        $ov = $this->actingAs($this->accountant, 'sanctum')->getJson('/api/v1/accountant/inventory?countType=monthly')->assertOk();
        $items = collect($ov->json('branches.0.items'))->keyBy('itemId');
        $this->assertEquals(-30.0, (float) $items[$this->flour->id]['changePct']);
        $this->assertTrue($items[$this->flour->id]['comparisonAvailable']);
        $this->assertNull($items[$this->cup->id]['prevQty']);
        $this->assertFalse($items[$this->cup->id]['comparisonAvailable']);

        // INV-04B: Final approval posts stock adjustment once and creates zero EmployeeMovement for operational variance
        $this->actingAs($this->accountant, 'sanctum')->postJson("/api/v1/company/me/operations/{$currMonthly->id}/approve")->assertOk();
        $this->actingAs($this->head, 'sanctum')->postJson("/api/v1/company/me/operations/{$currMonthly->id}/final-approve")->assertOk();
        $this->assertEquals(7.0, (float) BranchInventory::where('branch_id', $this->branchA->id)->where('item_id', $this->flour->id)->value('available_quantity'));
        $this->assertSame(0, EmployeeMovement::where('ref_operation_id', $currMonthly->id)->count());

        // WASTE-01C/D: changing responsibility bumps revision -> stale owner approval (409) until re-approved; finalApprove deducts stock once
        BranchInventory::where('branch_id', $this->branchA->id)->where('item_id', $this->flour->id)->update(['available_quantity' => 10]);
        $wasteOp = Operation::create([
            'public_id' => OperationSequence::next('WST'),
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'module_key' => 'waste',
            'source_module' => 'waste_damage_report',
            'amount' => 2000,
            'match' => 'exact',
            'origin' => 'mobile',
            'status' => Operation::STATUS_PENDING,
            'operation_date' => now(),
            'payload' => [
                'revision' => 1,
                'ownerApproval' => ['approved' => true, 'revision' => 1],
                'products' => [[
                    'itemId' => $this->flour->id,
                    'name' => 'SKU-FLOUR',
                    'qty' => 2,
                    'unitPriceHalalas' => 1000,
                    'value' => 2000,
                    'classification' => 'هدر',
                    'responsibility' => 'مطعم',
                ]],
            ],
        ]);

        // Reclassify to موظف -> bumps revision to 2, invalidating rev 1 ownerApproval
        $this->actingAs($this->accountant, 'sanctum')
            ->patchJson("/api/v1/company/me/waste/{$wasteOp->id}/products/0", ['responsibility' => 'موظف'])
            ->assertOk()
            ->assertJsonPath('revision', 2);

        $this->actingAs($this->accountant, 'sanctum')
            ->putJson("/api/v1/company/me/waste/{$wasteOp->id}/products/0/allocations", [
                'empAllocs' => [['employeeId' => $this->empA->id, 'amountHalalas' => 2000]],
            ])->assertOk()->assertJsonPath('revision', 3);

        // Stale owner approval (rev 1 != rev 3) blocked with 409
        $this->actingAs($this->accountant, 'sanctum')->postJson("/api/v1/company/me/waste/{$wasteOp->id}/approve")->assertStatus(409);

        // Owner approves revision 3 -> Accountant approves (still 10kg stock & 0 debit) -> Head final-approves (8kg stock & 2000 debit)
        $p = $wasteOp->fresh()->payload;
        $p['ownerApproval'] = ['approved' => true, 'revision' => 3];
        $wasteOp->update(['payload' => $p]);

        $this->actingAs($this->accountant, 'sanctum')->postJson("/api/v1/company/me/waste/{$wasteOp->id}/approve")->assertOk();
        $this->assertEquals(10.0, (float) BranchInventory::where('branch_id', $this->branchA->id)->where('item_id', $this->flour->id)->value('available_quantity'));
        $this->assertSame(0, EmployeeMovement::where('ref_operation_id', $wasteOp->id)->count());

        $this->actingAs($this->head, 'sanctum')->postJson("/api/v1/company/me/operations/{$wasteOp->id}/final-approve")->assertOk();
        $this->assertEquals(8.0, (float) BranchInventory::where('branch_id', $this->branchA->id)->where('item_id', $this->flour->id)->value('available_quantity'));
        $this->assertSame(2000, (int) EmployeeMovement::where('ref_operation_id', $wasteOp->id)->sum('amount'));

        // WASTE-KPI-A: PARTIAL day -> unavailable; COMPLETE days with 0 waste -> 0%
        $impSvc = app(ConsumptionImportService::class);
        $this->createFinalApprovedInventory($this->branchA->id, '2026-09-01');
        $this->createFinalApprovedInventory($this->branchA->id, '2026-09-02');
        $partialCov = [[
            'branch_code' => 'BR-A', 'business_date' => '2026-09-01', 'revision' => 1,
            'day_status' => 'PARTIAL', 'includes_waste' => 'FALSE', 'source_ref' => 'p-1',
        ]];
        $partialLines = [['branch_code' => 'BR-A', 'business_date' => '2026-09-01', 'item_code' => 'SKU-FLOUR', 'unit_code' => 'KG', 'consumed_qty' => 5, 'included_waste_qty' => 0]];
        $bp = $impSvc->previewParsedRows($partialCov, $partialLines, 'p.xlsx', 'hp', $this->company->id, null, $this->accountant);
        $impSvc->confirm($bp->id, $this->company->id, $this->accountant);

        app(MonthlyWeightedCostService::class)->recalculate($this->company->id, $this->branchA->id, $this->flour->id, '2026-09', 10, 10000, 0, 0, 0, 0, InventoryMonthlyCost::STATUS_APPROVED, $this->accountant->id);
        app(MonthlyWeightedCostService::class)->recalculate($this->company->id, $this->branchA->id, $this->cup->id, '2026-09', 10, 2000, 0, 0, 0, 0, InventoryMonthlyCost::STATUS_APPROVED, $this->accountant->id);

        $kpiPartial = app(WasteKpiService::class)->calculateForBranch($this->company->id, $this->branchA->id, '2026-09-01', '2026-09-01');
        $this->assertFalse($kpiPartial['available']);

        $completeCov = [[
            'branch_code' => 'BR-A', 'business_date' => '2026-09-02', 'revision' => 1,
            'day_status' => 'COMPLETE', 'includes_waste' => 'FALSE', 'source_ref' => 'c-1',
        ]];
        $completeLines = [
            ['branch_code' => 'BR-A', 'business_date' => '2026-09-02', 'item_code' => 'SKU-FLOUR', 'unit_code' => 'KG', 'consumed_qty' => 5, 'included_waste_qty' => 0],
            ['branch_code' => 'BR-A', 'business_date' => '2026-09-02', 'item_code' => 'SKU-CUP', 'unit_code' => 'EA', 'consumed_qty' => 0, 'included_waste_qty' => 0],
        ];
        $bc = $impSvc->previewParsedRows($completeCov, $completeLines, 'c.xlsx', 'hc', $this->company->id, null, $this->accountant);
        $impSvc->confirm($bc->id, $this->company->id, $this->accountant);

        $kpiZero = app(WasteKpiService::class)->calculateForBranch($this->company->id, $this->branchA->id, '2026-09-02', '2026-09-02');
        $this->assertTrue($kpiZero['available']);
        $this->assertEquals(0.0, (float) $kpiZero['wasteRatePct']);
    }

    public function test_mahmoud_review_point1_inventory_approved_first_then_consumption_and_zero_day(): void
    {
        $date = '2026-11-10';
        $invOp = Operation::create([
            'public_id' => OperationSequence::next('INV'),
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'module_key' => 'inventory',
            'amount' => 0,
            'match' => 'exact',
            'origin' => 'mobile',
            'status' => Operation::STATUS_PENDING,
            'operation_date' => $date,
            'payload' => [
                'countType' => 'daily',
                'items' => [[
                    'itemId' => $this->flour->id,
                    'name' => 'دقيق',
                    'opening' => 10,
                    'received' => 4,
                    'transfers' => 0,
                    'actualQty' => 14,
                    'unitPriceHalalas' => 1000,
                ]],
            ],
        ]);

        // Inventory can be approved & final-approved even while consumption is missing
        $this->actingAs($this->accountant, 'sanctum')->postJson("/api/v1/company/me/operations/{$invOp->id}/approve")->assertOk();
        $this->actingAs($this->head, 'sanctum')->postJson("/api/v1/company/me/operations/{$invOp->id}/final-approve")->assertOk();

        // Missing consumption -> awaiting_consumption, varianceQty = null
        $snapMissing = $this->actingAs($this->accountant, 'sanctum')
            ->getJson("/api/v1/accountant/inventory/branches/{$this->branchA->id}/daily-reconciliation?date={$date}")
            ->assertOk();
        $this->assertTrue($snapMissing->json('awaitingConsumption'));
        $this->assertSame('awaiting_consumption', $snapMissing->json('consumptionStatus'));
        $this->assertSame('بانتظار اكتمال الاستهلاك', $snapMissing->json('consumptionStatusAr'));
        $this->assertNull($snapMissing->json('items.0.varianceQty'));

        // Partial consumption -> still awaiting_consumption
        $impSvc = app(ConsumptionImportService::class);
        $bPartial = $impSvc->previewParsedRows(
            [['branch_code' => 'BR-A', 'business_date' => $date, 'revision' => 1, 'day_status' => 'PARTIAL', 'includes_waste' => 'FALSE', 'source_ref' => 'p-rev1']],
            [
                ['branch_code' => 'BR-A', 'business_date' => $date, 'item_code' => 'SKU-FLOUR', 'unit_code' => 'KG', 'consumed_qty' => 2, 'included_waste_qty' => 0],
                ['branch_code' => 'BR-A', 'business_date' => $date, 'item_code' => 'SKU-CUP', 'unit_code' => 'EA', 'consumed_qty' => 0, 'included_waste_qty' => 0],
            ],
            'p.xlsx',
            'hp-rev1',
            $this->company->id,
            null,
            $this->accountant
        );
        $impSvc->confirm($bPartial->id, $this->company->id, $this->accountant);

        $snapPartial = $this->actingAs($this->accountant, 'sanctum')
            ->getJson("/api/v1/accountant/inventory/branches/{$this->branchA->id}/daily-reconciliation?date={$date}")
            ->assertOk();
        $this->assertTrue($snapPartial->json('awaitingConsumption'));
        $this->assertNull($snapPartial->json('items.0.varianceQty'));

        // Explicit zero consumption with COMPLETE day_status -> computes final variance cleanly
        $bComplete = $impSvc->previewParsedRows(
            [['branch_code' => 'BR-A', 'business_date' => $date, 'revision' => 2, 'day_status' => 'COMPLETE', 'includes_waste' => 'FALSE', 'source_ref' => 'c-rev2']],
            [
                ['branch_code' => 'BR-A', 'business_date' => $date, 'item_code' => 'SKU-FLOUR', 'unit_code' => 'KG', 'consumed_qty' => 0, 'included_waste_qty' => 0],
                ['branch_code' => 'BR-A', 'business_date' => $date, 'item_code' => 'SKU-CUP', 'unit_code' => 'EA', 'consumed_qty' => 0, 'included_waste_qty' => 0],
            ],
            'c.xlsx',
            'hc-rev2',
            $this->company->id,
            null,
            $this->accountant
        );
        $impSvc->confirm($bComplete->id, $this->company->id, $this->accountant);

        $snapDone = $this->actingAs($this->accountant, 'sanctum')
            ->getJson("/api/v1/accountant/inventory/branches/{$this->branchA->id}/daily-reconciliation?date={$date}")
            ->assertOk();
        $this->assertFalse($snapDone->json('awaitingConsumption'));
        $this->assertSame('complete', $snapDone->json('consumptionStatus'));
        $this->assertEquals(0.0, (float) $snapDone->json('items.0.consumed'));
        $this->assertEquals(0.0, (float) $snapDone->json('items.0.varianceQty'));
        $this->assertSame('c-rev2', $snapDone->json('consumptionSourceRef'));
    }

    public function test_mahmoud_review_point2_waste_approved_after_count_before_inventory_final_preserves_8_units(): void
    {
        BranchInventory::where('branch_id', $this->branchA->id)->where('item_id', $this->flour->id)->update(['available_quantity' => 10]);
        $countedAt = now()->subMinutes(10);

        $invOp = Operation::create([
            'public_id' => OperationSequence::next('INV'),
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'module_key' => 'inventory',
            'amount' => 0,
            'match' => 'exact',
            'origin' => 'mobile',
            'status' => Operation::STATUS_PENDING,
            'operation_date' => now()->toDateString(),
            'payload' => [
                'countType' => 'daily',
                'countedAt' => $countedAt->toIso8601String(),
                'items' => [[
                    'itemId' => $this->flour->id,
                    'name' => 'دقيق',
                    'opening' => 10,
                    'received' => 0,
                    'consumed' => 0,
                    'transfers' => 0,
                    'actualQty' => 10,
                    'unitPriceHalalas' => 1000,
                ]],
            ],
        ]);

        // Waste of 2 units is final-approved BEFORE inventory final approval -> stock becomes 8
        $wasteOp = Operation::create([
            'public_id' => OperationSequence::next('WST'),
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'module_key' => 'waste',
            'source_module' => 'waste_damage_report',
            'amount' => 2000,
            'match' => 'exact',
            'origin' => 'mobile',
            'status' => Operation::STATUS_PENDING,
            'operation_date' => now(),
            'payload' => [
                'revision' => 1,
                'products' => [[
                    'itemId' => $this->flour->id,
                    'name' => 'دقيق',
                    'qty' => 2,
                    'unitPriceHalalas' => 1000,
                    'value' => 2000,
                    'classification' => 'هدر',
                    'responsibility' => 'مطعم',
                ]],
            ],
        ]);
        $this->actingAs($this->accountant, 'sanctum')->postJson("/api/v1/company/me/waste/{$wasteOp->id}/approve")->assertOk();
        $this->actingAs($this->head, 'sanctum')->postJson("/api/v1/company/me/operations/{$wasteOp->id}/final-approve")->assertOk();
        $this->assertEquals(8.0, (float) BranchInventory::where('branch_id', $this->branchA->id)->where('item_id', $this->flour->id)->value('available_quantity'));

        // Now final-approve inventory (counted 10 before the 2 waste) -> stock must STAY 8!
        $this->actingAs($this->accountant, 'sanctum')->postJson("/api/v1/company/me/operations/{$invOp->id}/approve")->assertOk();
        $this->actingAs($this->head, 'sanctum')->postJson("/api/v1/company/me/operations/{$invOp->id}/final-approve")->assertOk();
        $this->assertEquals(8.0, (float) BranchInventory::where('branch_id', $this->branchA->id)->where('item_id', $this->flour->id)->value('available_quantity'));

        $snap = $this->actingAs($this->accountant, 'sanctum')
            ->getJson("/api/v1/accountant/inventory/branches/{$this->branchA->id}/daily-reconciliation?date=".now()->toDateString())
            ->assertOk();
        $this->assertEquals(2.0, (float) $snap->json('items.0.waste'));
    }

    public function test_mahmoud_review_point3_accountant_only_post_approval_inventory_correction(): void
    {
        BranchInventory::where('branch_id', $this->branchA->id)->where('item_id', $this->flour->id)->update(['available_quantity' => 10]);
        $invOp = Operation::create([
            'public_id' => OperationSequence::next('INV'),
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'module_key' => 'inventory',
            'amount' => 0,
            'match' => 'exact',
            'origin' => 'mobile',
            'status' => Operation::STATUS_FINAL,
            'operation_date' => '2026-11-12',
            'payload' => [
                'countType' => 'daily',
                'items' => [[
                    'itemId' => $this->flour->id,
                    'name' => 'دقيق',
                    'opening' => 10,
                    'received' => 0,
                    'consumed' => 0,
                    'transfers' => 0,
                    'actualQty' => 10,
                    'unitPriceHalalas' => 1000,
                ]],
            ],
        ]);

        // Head Accountant cannot correct (accountant only)
        $this->actingAs($this->head, 'sanctum')
            ->postJson("/api/v1/accountant/inventory/operations/{$invOp->id}/correct", [
                'items' => [['itemId' => $this->flour->id, 'actualQty' => 9]],
            ])->assertStatus(403);

        // Authorized accountant corrects 10 -> 9 -> posts -1 stocktake_correction once and logs audit trail
        $res = $this->actingAs($this->accountant, 'sanctum')
            ->postJson("/api/v1/accountant/inventory/operations/{$invOp->id}/correct", [
                'items' => [['itemId' => $this->flour->id, 'actualQty' => 9, 'reason' => 'تصحيح خطأ عد']],
            ])->assertOk();

        $this->assertSame(1, count($res->json('correctionHistory')));
        $this->assertEquals(10.0, (float) $res->json('correctionHistory.0.oldQty'));
        $this->assertEquals(9.0, (float) $res->json('correctionHistory.0.newQty'));
        $this->assertSame($this->accountant->id, $res->json('correctionHistory.0.correctedById'));
        $this->assertEquals(9.0, (float) BranchInventory::where('branch_id', $this->branchA->id)->where('item_id', $this->flour->id)->value('available_quantity'));
        $this->assertSame(1, InventoryStockMovement::where('operation_id', $invOp->id)->where('movement_type', 'stocktake_correction')->count());
    }

    public function test_xt24_correction_5_to_4_audits_once_and_carries_weighted_cost_22_without_purchases(): void
    {
        BranchInventory::where('branch_id', $this->branchA->id)->where('item_id', $this->flour->id)->update(['available_quantity' => 5]);
        $invOp = Operation::create([
            'public_id' => OperationSequence::next('INV'),
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'module_key' => 'inventory',
            'amount' => 0,
            'match' => 'exact',
            'origin' => 'mobile',
            'status' => Operation::STATUS_FINAL,
            'operation_date' => '2026-11-12',
            'payload' => [
                'countType' => 'monthly',
                'items' => [[
                    'itemId' => $this->flour->id,
                    'name' => 'دقيق',
                    'opening' => 5,
                    'received' => 0,
                    'consumed' => 0,
                    'transfers' => 0,
                    'actualQty' => 5,
                    'unitPriceHalalas' => 2000,
                ]],
            ],
        ]);

        $this->actingAs($this->accountant, 'sanctum')
            ->postJson("/api/v1/accountant/inventory/operations/{$invOp->id}/correct", [
                'items' => [['itemId' => $this->flour->id, 'actualQty' => 4, 'reason' => 'XT-24 synthetic correction']],
            ])->assertOk()
            ->assertJsonPath('correctionHistory.0.oldQty', 5)
            ->assertJsonPath('correctionHistory.0.newQty', 4)
            ->assertJsonPath('correctionHistory.0.correctedById', $this->accountant->id);

        $this->assertEquals(4.0, (float) BranchInventory::where('branch_id', $this->branchA->id)->where('item_id', $this->flour->id)->value('available_quantity'));
        $this->assertSame(1, InventoryStockMovement::where('operation_id', $invOp->id)->where('movement_type', 'stocktake_correction')->count());

        $costs = app(MonthlyWeightedCostService::class);
        $november = $costs->recalculate(
            $this->company->id, $this->branchA->id, $this->flour->id,
            '2026-11', 10.0, 20000, 5.0, 13000, 0.0, 0,
            InventoryMonthlyCost::STATUS_APPROVED, $this->accountant->id
        );
        $this->assertSame(2200, (int) $november->unit_cost_halalas, '10 @ 20 + 5 @ 26 must yield weighted cost 22');

        $december = $costs->recalculate(
            $this->company->id, $this->branchA->id, $this->flour->id,
            '2026-12', 7.0, 15400, 0.0, 0
        );
        $this->assertSame(2200, (int) $december->unit_cost_halalas, 'next month with no purchases must carry cost 22');
    }

    public function test_mahmoud_review_point4_waste_freezes_weighted_cost_on_approval_and_employee_charge(): void
    {
        $ym = now()->format('Y-m');
        app(MonthlyWeightedCostService::class)->recalculate(
            $this->company->id,
            $this->branchA->id,
            $this->flour->id,
            $ym,
            10,
            25000, // 25.00 SAR (2500 halalas/kg)
            0,
            0,
            0,
            0,
            InventoryMonthlyCost::STATUS_PROVISIONAL,
            null
        );

        $wasteOp = Operation::create([
            'public_id' => OperationSequence::next('WST'),
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'module_key' => 'waste',
            'source_module' => 'waste_damage_report',
            'amount' => 2000,
            'match' => 'exact',
            'origin' => 'mobile',
            'status' => Operation::STATUS_PENDING,
            'operation_date' => now(),
            'payload' => [
                'revision' => 1,
                'ownerApproval' => ['approved' => true, 'revision' => 1],
                'products' => [[
                    'itemId' => $this->flour->id,
                    'name' => 'دقيق',
                    'qty' => 2,
                    'unitPriceHalalas' => 1000, // stale payload price; frozen weighted cost 2500 must win
                    'value' => 2000,
                    'classification' => 'هدر',
                    'responsibility' => 'موظف',
                    'empAllocs' => [['employeeId' => $this->empA->id, 'employeeName' => 'EMP A', 'amountHalalas' => 2000]],
                ]],
            ],
        ]);

        $stock = BranchInventory::where('branch_id', $this->branchA->id)->where('item_id', $this->flour->id)->sole();
        $opening = (float) $stock->available_quantity;
        $this->actingAs($this->accountant, 'sanctum')->postJson("/api/v1/company/me/waste/{$wasteOp->id}/approve")->assertOk();
        $this->assertEquals($opening, $stock->fresh()->available_quantity);
        $this->assertSame(0, EmployeeMovement::where('ref_operation_id', $wasteOp->id)->count());
        $this->actingAs($this->head, 'sanctum')->postJson("/api/v1/company/me/operations/{$wasteOp->id}/final-approve")->assertOk();

        // Both stock movement AND employee debit use frozen 2500 * 2 = 5000 halalas
        $this->assertSame(5000, (int) InventoryStockMovement::where('operation_id', $wasteOp->id)->where('movement_type', 'waste_out')->value('total_cost_halalas'));
        $this->assertSame(5000, (int) EmployeeMovement::where('ref_operation_id', $wasteOp->id)->sum('amount'));

        $this->assertEquals($opening - 2, $stock->fresh()->available_quantity);
        $this->assertSame(1, InventoryStockMovement::where('operation_id', $wasteOp->id)->where('movement_type', 'waste_out')->count());
        $this->assertSame(1, EmployeeMovement::where('employee_id', $this->empA->id)->where('ref_operation_id', $wasteOp->id)->count());

        // Later purchase changes monthly weighted cost to 40.00 SAR (4000 halalas) -> frozen waste & charge stay 5000!
        app(MonthlyWeightedCostService::class)->recalculate(
            $this->company->id,
            $this->branchA->id,
            $this->flour->id,
            $ym,
            10,
            25000,
            20,
            95000,
            0,
            0,
            InventoryMonthlyCost::STATUS_APPROVED,
            $this->accountant->id
        );

        $this->assertSame(5000, (int) InventoryStockMovement::where('operation_id', $wasteOp->id)->where('movement_type', 'waste_out')->value('total_cost_halalas'));
        $this->assertSame(5000, (int) EmployeeMovement::where('ref_operation_id', $wasteOp->id)->sum('amount'));
    }

    public function test_mahmoud_review_point5_multi_item_transfer_idempotency_and_receiver_branch_manager_only(): void
    {
        // Distinct sender costs expose item mix-ups even when both lines move ten units.
        foreach ([[$this->flour, 50, 1175], [$this->cup, 100, 225]] as [$item, $opening, $unitCost]) {
            app(MonthlyWeightedCostService::class)->recalculate(
                $this->company->id, $this->branchB->id, $item->id, now()->format('Y-m'),
                $opening, $opening * $unitCost, 0, 0, 0, 0,
                InventoryMonthlyCost::STATUS_APPROVED, $this->accountant->id
            );
        }
        $order = PurchaseOrder::create([
            'order_number' => 'IT-MULTI-001',
            'order_type' => OrderType::INTERNAL_TRANSFER,
            'branch_id' => $this->branchA->id,
            'from_branch_id' => $this->branchB->id,
            'sourceable_type' => Branch::class,
            'sourceable_id' => $this->branchB->id,
            'requested_by' => $this->managerA->id,
            'status' => OrderStatus::PENDING,
            'total_amount' => 200,
        ]);
        $item1 = PurchaseOrderItem::create([
            'purchase_order_id' => $order->id,
            'item_id' => $this->flour->id,
            'item_name' => 'دقيق',
            'unit_of_measurement' => 'kg',
            'quantity_ordered' => 10,
            'unit_price' => 10,
            'total_price' => 100,
            'status' => 'pending',
        ]);
        $item2 = PurchaseOrderItem::create([
            'purchase_order_id' => $order->id,
            'item_id' => $this->cup->id,
            'item_name' => 'أكواب',
            'unit_of_measurement' => 'piece',
            'quantity_ordered' => 10,
            'unit_price' => 10,
            'total_price' => 100,
            'status' => 'pending',
        ]);

        $this->actingAs($this->managerB, 'sanctum')
            ->postJson("/api/v1/purchase/pending/{$order->id}/approve-transfer", [
                'action' => 'approve_all',
                'ready_time' => '1_hour',
            ])->assertOk();

        $this->actingAs($this->managerA, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/orders/{$order->id}/receive-internal-transfer", [
                'items' => [
                    ['purchase_order_item_id' => $item1->id, 'quantity_received' => 8],
                    ['purchase_order_item_id' => $item2->id, 'quantity_received' => 7],
                ],
            ])->assertCreated();

        // Accountant (not BranchManager) is rejected 403
        $this->actingAs($this->accountant, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/orders/{$order->id}/close-transfer-variance", [
                'resolution' => 'late_receipt',
                'idempotency_key' => 'multi-idem-1',
            ])->assertStatus(403);

        // Receiver BranchManager closes multi-item variance with idempotency_key -> succeeds & replays cleanly
        $this->actingAs($this->managerA, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/orders/{$order->id}/close-transfer-variance", [
                'resolution' => 'late_receipt',
                'reason' => 'وصول متأخر للكميات المتبقية',
                'idempotency_key' => 'multi-idem-1',
            ])->assertOk()
            ->assertJsonCount(2, 'data.closed_variance_ids');

        $replay = $this->actingAs($this->managerA, 'sanctum')
            ->postJson("/api/v1/purchase/receiving/orders/{$order->id}/close-transfer-variance", [
                'resolution' => 'late_receipt',
                'idempotency_key' => 'multi-idem-1',
            ])->assertOk();
        $this->assertTrue((bool) $replay->json('data.idempotent_replay'));
        foreach ([[$this->flour, 50, 1175], [$this->cup, 100, 225]] as [$item, $opening, $unitCost]) {
            foreach ([[$this->branchA, $opening + 10], [$this->branchB, $opening - 10]] as [$branch, $expected]) {
                $stock = BranchInventory::where('branch_id', $branch->id)->where('item_id', $item->id)->sole();
                $this->assertEquals($expected, $stock->available_quantity);
            }
            $incoming = InventoryStockMovement::where('branch_id', $this->branchA->id)
                ->where('movement_type', 'transfer_in')->where('item_id', $item->id)->get();
            $this->assertCount(2, $incoming);
            $this->assertEquals(10, $incoming->sum('qty_delta'));
            $this->assertEquals(10 * $unitCost, $incoming->sum('total_cost_halalas'));
            foreach ($incoming as $movement) {
                $this->assertSame($unitCost, (int) $movement->unit_cost_halalas);
            }
        }
        $this->assertSame(4, InventoryStockMovement::where('movement_type', 'transfer_in')->count());
    }
    /** @return array{0: PurchaseOrder, 1: array{0: PurchaseOrderItem, 1: PurchaseOrderItem}} */
    private function createG01TransferFixture(string $suffix): array
    {
        $order = PurchaseOrder::create([
            'order_number' => 'IT-G01-'.strtoupper($suffix).'-'.strtoupper(\Illuminate\Support\Str::random(5)),
            'order_type' => OrderType::INTERNAL_TRANSFER,
            'branch_id' => $this->branchA->id,
            'to_branch_id' => $this->branchA->id,
            'from_branch_id' => $this->branchB->id,
            'sourceable_type' => Branch::class,
            'sourceable_id' => $this->branchB->id,
            'requested_by' => $this->managerA->id,
            'status' => OrderStatus::PENDING,
            'total_amount' => 300,
        ]);
        $lines = [];
        foreach ([[$this->flour, 10], [$this->cup, 10]] as [$item, $quantity]) {
            $line = PurchaseOrderItem::create([
                'purchase_order_id' => $order->id,
                'item_id' => $item->id,
                'item_name' => $item->name,
                'unit_of_measurement' => $item->unit_of_measurement ?? ($item->id === $this->flour->id ? 'kg' : 'piece'),
                'quantity_ordered' => $quantity,
                'quantity_confirmed' => $quantity,
                'unit_price' => 15,
                'total_price' => $quantity * 15,
                'status' => 'pending',
            ]);
            $lines[] = $line;

        }

        foreach ([$this->flour, $this->cup] as $item) {
            BranchItem::where('branch_id', $this->branchB->id)->where('item_id', $item->id)->increment('quantity', 1000);
            BranchInventory::where('branch_id', $this->branchB->id)->where('item_id', $item->id)->increment('available_quantity', 1000);
        }
        $this->actingAs($this->managerB, 'sanctum')
            ->postJson("/api/v1/purchase/pending/{$order->id}/approve-transfer", [
                'action' => 'approve_all',
                'ready_time' => '1_hour',
            ])
            ->assertOk();
        return [$order, $lines];
    }

    /** @return array{0: PurchaseOrder, 1: array{0: PurchaseOrderItem, 1: PurchaseOrderItem}} */
    private function createG01TransferFixtureWithoutVariance(string $suffix): array
    {
        $order = PurchaseOrder::create([
            'order_number' => 'IT-G01-'.strtoupper($suffix).'-'.strtoupper(\Illuminate\Support\Str::random(5)),
            'order_type' => OrderType::INTERNAL_TRANSFER,
            'branch_id' => $this->branchA->id,
            'to_branch_id' => $this->branchA->id,
            'from_branch_id' => $this->branchB->id,
            'sourceable_type' => Branch::class,
            'sourceable_id' => $this->branchB->id,
            'requested_by' => $this->managerA->id,
            'status' => OrderStatus::FULLY_APPROVED,
            'total_amount' => 300,
        ]);
        $lines = [];
        foreach ([[$this->flour, 10], [$this->cup, 10]] as [$item, $quantity]) {
            $lines[] = PurchaseOrderItem::create([
                'purchase_order_id' => $order->id,
                'item_id' => $item->id,
                'item_name' => $item->name,
                'unit_of_measurement' => $item->unit_of_measurement ?? 'piece',
                'quantity_ordered' => $quantity,
                'quantity_confirmed' => $quantity,
                'unit_price' => 15,
                'total_price' => $quantity * 15,
                'status' => 'confirmed',
            ]);
        }

        return [$order, $lines];
    }
}
