<?php

namespace Tests\Feature;

use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Admin\Models\ApprovalStep;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabIdentityMap;
use Modules\Admin\Models\AsabNotification;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Operation;
use Modules\Admin\Services\ErpBatchService;
use Modules\Admin\Services\InventoryReconciliationService;
use Modules\Admin\Services\PurchaseOrderBridgeService;
use Modules\Admin\Services\MonthlyWeightedCostService;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\BrandOwner\Models\BrandManager;
use Modules\BrandOwner\Models\BrandOwner;
use Modules\Inventory\Models\InventoryMonthlyCost;
use Modules\Inventory\Models\InventoryStockMovement;
use Modules\Purchase\Enums\InspectionQuality;
use Modules\Purchase\Enums\OrderStatus;
use Modules\Purchase\Enums\ReturnRequiredAction;
use Modules\Purchase\Enums\ReturnStatus;
use Modules\Purchase\Enums\OrderType;
use Modules\Purchase\Models\BranchInventory;
use Modules\Purchase\Models\BranchItem;
use Modules\Purchase\Models\GoodsReceipt;
use Modules\Purchase\Models\Item;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Models\PurchaseOrderItem;
use Modules\Purchase\Models\PurchaseVariance;
use Modules\Purchase\Services\PurchaseDecisionReminders;
use Modules\Purchase\Services\PurchaseTolerancePolicy;
use Modules\Purchase\Services\ReturnManagementService;
use Modules\Supplier\Models\Supplier;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class PurchaseReceiptPriceApprovalTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $company;

    private Branch $branch;

    private BranchManager $manager;

    private AsabUser $accountant;

    private Supplier $supplier;

    private Item $itemA;

    private Item $itemB;

    private Item $itemUnlisted;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = AsabCompany::create([
            'name' => 'Stage 1 R1 Co',
            'plan' => 'Professional',
            'status' => 'active',
        ]);
        $brand = AsabBrand::create([
            'company_id' => $this->company->id,
            'name' => 'Brand R1',
            'abbr' => 'R1',
            'sub_status' => 'active',
            'status' => 'active',
        ]);
        $this->branch = Branch::factory()->create([
            'asab_company_id' => $this->company->id,
            'asab_brand_id' => $brand->id,
        ]);
        $this->manager = BranchManager::factory()->create(['branch_id' => $this->branch->id]);
        $this->accountant = AsabUser::create([
            'company_id' => $this->company->id,
            'name' => 'R1 Accountant',
            'email' => 'r1-acc@test.local',
            'password' => 'secret123',
            'status' => 'active',
        ]);
        AsabUserRole::create([
            'user_id' => $this->accountant->id,
            'role_key' => 'accountant',
            'scope' => 'all',
        ]);
        CompanyUser::create([
            'user_id' => $this->accountant->id,
            'company_id' => $this->company->id,
            'role_key' => 'accountant',
            'status' => 'active',
        ]);
        $this->supplier = Supplier::create([
            'name' => 'R1 Supplier',
            'email' => 'supplier-r1@test.local',
            'password' => 'secret123',
            'is_active' => true,
        ]);
        $this->itemA = Item::create(['name' => 'Flour A', 'unit' => 'kg', 'is_active' => true]);
        $this->itemB = Item::create(['name' => 'Sugar B', 'unit' => 'kg', 'is_active' => true]);
        $this->itemUnlisted = Item::create(['name' => 'Gift Mint', 'unit' => 'kg', 'is_active' => true]);
        foreach ([
            [$this->itemA, 30.00],
            [$this->itemB, 20.00],
            [$this->itemUnlisted, 10.00],
        ] as [$item, $price]) {
            BranchItem::create([
                'branch_id' => $this->branch->id,
                'item_id' => $item->id,
                'price' => $price,
                'quantity' => 0,
            ]);
        }
    }

    private function createOrderWithItems(array $lines, OrderType $orderType = OrderType::DIRECT_SUPPLIER): array
    {
        $subtotal = 0.0;
        foreach ($lines as $line) {
            $subtotal += $line['qty'] * $line['price'];
        }
        $order = PurchaseOrder::create([
            'order_type' => $orderType,
            'status' => OrderStatus::CONFIRMED,
            'branch_id' => $this->branch->id,
            'requested_by' => $this->manager->id,
            'sourceable_type' => Supplier::class,
            'sourceable_id' => $this->supplier->id,
            'supplier_id' => $this->supplier->id,
            'subtotal' => round($subtotal, 2),
            'tax_rate' => 15.00,
            'tax_amount' => round($subtotal * 0.15, 2),
            'total_amount' => round($subtotal * 1.15, 2),
        ]);

        $orderItems = [];
        foreach ($lines as $line) {
            $item = $line['item'];
            $orderItems[] = PurchaseOrderItem::create([
                'purchase_order_id' => $order->id,
                'item_id' => $item->id,
                'item_name' => $item->name,
                'quantity_ordered' => $line['qty'],
                'quantity_confirmed' => $line['qty'],
                'unit_price' => $line['price'],
                'total_price' => round($line['qty'] * $line['price'], 2),
                'unit_of_measurement' => 'kg',
                'status' => 'confirmed',
            ]);
        }

        return [$order, $orderItems];
    }

    private function procurement(string $scope = 'all', array $scopeIds = [], ?string $company = null): AsabUser
    {
        $actor = AsabUser::create(['company_id' => $company ?? $this->company->id, 'name' => 'Price reviewer',
            'email' => uniqid().'@price.test', 'password' => 'secret123', 'status' => 'active']);
        AsabUserRole::create(array_merge(['user_id' => $actor->id, 'role_key' => 'procurement', 'scope' => $scope], $scopeIds));
        CompanyUser::create(['company_id' => $actor->company_id, 'user_id' => $actor->id,
            'role_key' => 'procurement', 'status' => 'active']);
        return $actor;
    }

    private function receipt(float $received = 10, OrderType $type = OrderType::VIA_PURCHASING_OFFICER): GoodsReceipt
    {
        [$order, [$line]] = $this->createOrderWithItems([['item' => $this->itemA, 'qty' => 10, 'price' => 30]], $type);
        $this->actingAs($this->manager, 'sanctum')->postJson("/api/v1/purchase/receiving/orders/{$order->id}/start", [
            'items' => [['item_id' => $line->id, 'quantity_received' => $received, 'quality' => 'normal']],
            'document_type' => 'delivery_note',
        ])->assertStatus(201);
        $receipt = GoodsReceipt::where('purchase_order_id', $order->id)->firstOrFail();
        $this->invoice($receipt, $received * 35);
        return $receipt;
    }

    private function invoice(GoodsReceipt $receipt, float $amount): void
    {
        $line = $receipt->items()->firstOrFail();
        $unitPrice = number_format($amount / max(0.001, (float) $line->quantity_received), 6, '.', '');
        $this->actingAs($this->manager, 'sanctum')->postJson("/api/v1/purchase/receiving/{$receipt->id}/invoice", [
            'invoice_number' => 'PRICE-INV-'.$receipt->id, 'invoice_date' => today()->toDateString(),
            'invoice_lines' => [['purchase_order_item_id' => $line->purchase_order_item_id, 'unit_price' => $unitPrice]],
            'tax_rate' => 15,
        ])->assertStatus(201);
    }

    private function invoiceWithoutLineEvidence(GoodsReceipt $receipt, float $amount): void
    {
        $this->actingAs($this->manager, 'sanctum')->postJson("/api/v1/purchase/receiving/{$receipt->id}/invoice", [
            'invoice_number' => 'PRICE-AGG-INV-'.$receipt->id, 'invoice_date' => today()->toDateString(),
            'amount_before_tax' => $amount, 'tax_rate' => 15,
        ])->assertStatus(201);
    }

    private function review(GoodsReceipt $receipt, AsabUser $actor): array
    {
        $isDecisionMaker = $actor->roleAssignments()->whereIn('role_key', ['branch-manager', 'brand-owner', 'brand-manager'])->exists();
        $url = $isDecisionMaker
            ? "/api/v1/purchase/receiving/{$receipt->id}/decisions/price"
            : "/api/v1/procurement/receiving/{$receipt->id}/price-review";

        $response = $this->actingAs($actor, 'sanctum')->getJson($url);
        $this->assertSame(200, $response->status(), 'Price review denied for roles ['
            .$actor->roleAssignments()->pluck('role_key')->implode(',').'] at '.$url.': '.$response->getContent());
        return $response->json();
    }

    private function approve(GoodsReceipt $receipt, AsabUser $actor, ?array $review = null): Operation
    {
        $review ??= $this->review($receipt, $actor);
        $url = "/api/v1/purchase/receiving/{$receipt->id}/decisions/price/approve";
        $res = $this->actingAs($actor, 'sanctum')->postJson($url, [
            'context_hash' => $review['context_hash'], 'receipt_item_ids' => array_column($review['lines'], 'receipt_item_id'),
            'reason' => 'Reviewed current invoice and available/reserved allocation',
        ])->assertOk();
        return Operation::withoutGlobalScopes()->findOrFail($res->json('id'));
    }

    private function assertValue(GoodsReceipt $receipt, int $value, int $pending, float $quantity = 10): void
    {
        $movements = InventoryStockMovement::where('source_type', 'goods_receipt')->where('source_id', $receipt->id)->get();
        $this->assertSame($value, (int) $movements->sum('total_cost_halalas'));
        $this->assertEquals($quantity, $movements->sum('qty_delta'));
        $this->assertSame($pending, (int) $receipt->fresh()->pending_cost_delta_halalas);
    }

    public function test_price_production_approval_revoke_replay_and_supersession(): void
    {
        $receipt = $this->receipt();
        $actor = $this->procurementDecisionMaker('brand-owner');
        $this->assertValue($receipt, 30000, 5000);
        $op = $this->approve($receipt, $actor);
        $this->assertValue($receipt, 35000, 0);
        $step = ApprovalStep::where('operation_id', $op->id)->firstOrFail();
        $this->assertSame($actor->id, $step->actor_user_id);
        $this->assertSame('approve', $step->action);
        $this->assertNotEmpty($step->meta['seal']);
        $this->assertSame($op->id, $this->approve($receipt, $actor)->id);
        $this->assertSame(2, InventoryStockMovement::where('source_id', $receipt->id)->count());
        $this->invoice($receipt, 275);
        $this->assertValue($receipt, 35000, -7500); // new price remains pending; posted authorized value is retained
        $this->assertSame([], app(\Modules\Purchase\Services\ReceiptPriceApprovalService::class)
            ->authorizedLines($receipt->fresh('purchaseOrder'), $receipt->fresh('invoice')->invoice));
        $next = $this->approve($receipt, $actor);
        $this->assertValue($receipt, 27500, 0);
        $this->assertSame(Operation::STATUS_REJECTED, $op->fresh()->status);
        $this->assertSame('superseded', $op->fresh()->reject_reason);
        $this->actingAs($actor, 'sanctum')->postJson("/api/v1/procurement/receiving/{$receipt->id}/price-approvals/{$next->id}/revoke",
            ['reason' => 'Supplier document withdrawn'])->assertOk();
        $this->assertValue($receipt, 30000, -2500);
        $this->invoice($receipt, 275);
        $this->assertValue($receipt, 30000, -2500);
        $this->assertSame(1, ApprovalStep::where('operation_id', $next->id)->where('action', 'revoke')->count());
        // A generic financial endpoint must not give procurement its accountant/head authority.
        $this->actingAs($actor, 'sanctum')->postJson("/api/v1/operations/{$next->id}/approve", [])->assertForbidden();
    }

    public function test_price_rejects_stale_review_and_does_not_resurrect_approval_after_a_b_a(): void
    {
        $receipt = $this->receipt(); $actor = $this->directActor('brand-owner');
        $old = $this->review($receipt, $actor);
        $this->approve($receipt, $actor, $old);
        $this->invoice($receipt, 320);
        $this->invoice($receipt, 350);
        $this->actingAs($actor, 'sanctum')->postJson("/api/v1/purchase/receiving/{$receipt->id}/decisions/price/approve", [
            'context_hash' => $old['context_hash'], 'receipt_item_ids' => array_column($old['lines'], 'receipt_item_id'),
            'reason' => 'Old review',
        ])->assertStatus(409)->assertJsonPath('error.code', 'STALE_PRICE_REVIEW');
        $this->assertSame([], app(\Modules\Purchase\Services\ReceiptPriceApprovalService::class)
            ->authorizedLines($receipt->fresh('purchaseOrder'), $receipt->fresh('invoice')->invoice));
        $this->assertSame(1, Operation::withoutGlobalScopes()->where('source_id', $receipt->id)->count());
    }

    public function test_price_deleted_revoked_forged_and_changed_provenance_cannot_authorize(): void
    {
        $receipt = $this->receipt(); $actor = $this->directActor('brand-owner');
        foreach (['deleted', 'revoked', 'payload', 'step', 'actor', 'scope', 'membership', 'tenant', 'branch', 'superseded'] as $case) {
            // Issue through HTTP first; then tamper persisted state, never seed positive approval evidence.
            $op = $this->approve($receipt, $actor);
            $role = $actor->roleAssignments()->firstOrFail();
            $originalRole = $role->only(['scope', 'branch_ids', 'restaurant_ids', 'brand_ids']);
            $membership = CompanyUser::where('user_id', $actor->id)->firstOrFail();
            $step = ApprovalStep::where('operation_id', $op->id)->where('action', 'approve')->firstOrFail();
            if ($case === 'deleted') $op->delete();
            if ($case === 'revoked') $op->update(['status' => 'rejected']);
            if ($case === 'payload') { $payload = $op->payload; $payload['reason'] = 'forged'; $op->update(['payload' => $payload]); }
            if ($case === 'step') $step->update(['meta' => ['seal' => str_repeat('0',64)]]);
            if ($case === 'actor') $actor->update(['status' => 'inactive']);
            if ($case === 'scope') $role->update(['scope' => 'branch', 'branch_ids' => []]);
            if ($case === 'membership') $membership->update(['status' => 'inactive']);
            if ($case === 'tenant') $op->update(['company_id' => AsabCompany::create(['name'=>'Other','plan'=>'Professional','status'=>'active'])->id]);
            if ($case === 'branch') $op->update(['branch_id' => Branch::factory()->create(['asab_company_id'=>$this->company->id])->id]);
            if ($case === 'superseded') $op->update(['reject_reason' => 'superseded']);
            $this->invoice($receipt, 350);
            $this->assertValue($receipt, 30000, 5000);
            $actor->update(['status' => 'active']);
            $role->update($originalRole);
            $membership->update(['status' => 'active']);
            // Invalid current decisions never fall back to any prior approved record.
        }
    }

    public function test_price_empty_restricted_wrong_hierarchy_tenant_and_role_are_denied(): void
    {
        $receipt = $this->receipt();
        $otherCompany = AsabCompany::create(['name'=>'Other tenant','plan'=>'Professional','status'=>'active']);
        $otherBranch = Branch::factory()->create(['asab_company_id'=>$this->company->id]);
        $wrongBrand = AsabBrand::create(['company_id'=>$this->company->id,'name'=>'Other brand','status'=>'active','sub_status'=>'active']);
        $wrongRestaurant = \Modules\Admin\Models\AsabRestaurant::create(['company_id'=>$this->company->id,
            'brand_id'=>$wrongBrand->id,'name'=>'Other restaurant','status'=>'active']);
        foreach ([['branch',[]], ['restaurant',[]], ['brand',[]],
            ['branch',['branch_ids'=>[$otherBranch->id]]], ['brand',['brand_ids'=>[$wrongBrand->id]]],
            ['restaurant',['restaurant_ids'=>[$wrongRestaurant->id]]]] as [$scope,$ids]) {
            $actor = $this->procurement($scope,$ids);
            $this->actingAs($actor,'sanctum')->getJson("/api/v1/procurement/receiving/{$receipt->id}/price-review")->assertForbidden();
        }
        $foreign = $this->procurement('all', [], $otherCompany->id);
        $this->actingAs($foreign,'sanctum')->getJson("/api/v1/procurement/receiving/{$receipt->id}/price-review")->assertForbidden();
        $this->actingAs($this->accountant,'sanctum')->getJson("/api/v1/procurement/receiving/{$receipt->id}/price-review")->assertForbidden();
        $this->assertValue($receipt,30000,5000);
        $this->assertSame(0, Operation::withoutGlobalScopes()->where('source_id',$receipt->id)->count());
    }

    public function test_price_hierarchical_brand_restaurant_and_platform_paths_and_wrong_line_denial(): void
    {
        $receipt=$this->receipt();
        $restaurant=\Modules\Admin\Models\AsabRestaurant::create(['company_id'=>$this->company->id,
            'brand_id'=>$this->branch->asab_brand_id,'name'=>'In scope','status'=>'active']);
        $this->branch->update(['asab_restaurant_id'=>$restaurant->id]);
        foreach ([['brand',['brand_ids'=>[$this->branch->asab_brand_id]]], ['restaurant',['restaurant_ids'=>[$restaurant->id]]]] as [$scope,$ids]) {
            $actor=$this->procurement($scope,$ids);
            $response = $this->actingAs($actor,'sanctum')->getJson("/api/v1/procurement/receiving/{$receipt->id}/price-review");
            $this->assertSame(200, $response->status(), "Expected scoped procurement review for scope {$scope}; response: {$response->getContent()}");
        }
        $actor=$this->procurement(); $actor->update(['company_id'=>null]);
        $review=$this->review($receipt,$actor);
        $this->actingAs($actor,'sanctum')->postJson("/api/v1/procurement/receiving/{$receipt->id}/price-approvals",[
            'context_hash'=>$review['context_hash'],'receipt_item_ids'=>[(string) \Illuminate\Support\Str::uuid()],
            'reason'=>'Wrong line',
        ])->assertForbidden();
        // The receipt remains at its unapproved value after a malformed procurement decision.
        $this->assertValue($receipt,30000,5000);
    }

    public function test_price_reserved_excess_stays_reserved_and_procurement_cannot_decide_for_direct_supplier(): void
    {
        $receipt=$this->receipt(13); $actor=$this->directActor('brand-owner');
        $this->assertValue($receipt,30000,15500);
        $review = $this->review($receipt,$actor);
        $this->assertNull($review['lines'][0]['assessment']);
        $this->actingAs($actor,'sanctum')->postJson("/api/v1/purchase/receiving/{$receipt->id}/decisions/price/approve", [
            'context_hash'=>$review['context_hash'],'receipt_item_ids'=>[$receipt->items()->firstOrFail()->id],
            'reason'=>'Pending excess remains outside price approval',
        ])->assertConflict()->assertJsonPath('error.code','PURCHASE_LINE_EVIDENCE_REQUIRED');
        $this->assertValue($receipt,30000,15500);
        $this->assertSame('pending_excess_and_price_approval',$receipt->fresh()->cost_adjustment_status);
        $this->assertEquals(3,$receipt->items()->sum('quantity_excess_reserved'));
        $this->assertEquals(10,BranchInventory::where('branch_id',$this->branch->id)->where('item_id',$this->itemA->id)->value('available_quantity'));
        $direct=$this->receipt(10,OrderType::DIRECT_SUPPLIER);
        $this->actingAs($actor,'sanctum')->getJson("/api/v1/procurement/receiving/{$direct->id}/price-review")
            ->assertForbidden()->assertJsonPath('error.code','WRONG_ROLE');
        $this->actingAs($actor,'sanctum')->postJson("/api/v1/procurement/receiving/{$direct->id}/price-approvals",[
            'context_hash'=>str_repeat('0',64),'receipt_item_ids'=>[$direct->items()->first()->id], 'reason'=>'Forbidden',
        ])->assertForbidden();
        $this->assertValue($direct,30000,5000);
    }

    public function test_direct_price_approval_uses_pretax_line_threshold_and_immutable_supplier_evidence(): void
    {
        $branchManager = $this->directActor('branch-manager');
        $owner = $this->directActor('brand-owner');
        $brandManager = $this->directActor('brand-manager');
        foreach ([
            ['1000.00', '1049.99', 4999, 5000, $branchManager, 0],
            ['1000.00', '1050.00', 5000, 5000, $branchManager, 15],
            ['1000.00', '1050.01', 5001, 5000, $owner, 15],
            ['3000.00', '3100.00', 10000, 10000, $branchManager, 15],
            ['3000.00', '3100.01', 10001, 10000, $brandManager, 0],
        ] as [$original, $updated, $variance, $limit, $actor, $taxRate]) {
            [$order, [$source]] = $this->createOrderWithItems([['item' => $this->itemA, 'qty' => 1, 'price' => $original]]);
            $receipt = $this->directReceive($order, $source, 1);
            $this->invoiceWithoutLineEvidence($receipt, (float) $updated);
            $url = "/api/v1/purchase/receiving/{$receipt->id}/decisions/price";
            $review = $this->actingAs($branchManager, 'sanctum')->getJson($url)->assertOk()->json();
            $line = $receipt->items()->firstOrFail();
            $this->postJson($url.'/approve', [
                'context_hash' => $review['context_hash'], 'receipt_item_ids' => [$line->id], 'reason' => 'Review aggregate',
            ])->assertConflict()->assertJsonPath('error.code', 'PURCHASE_LINE_EVIDENCE_REQUIRED');

            $this->directInvoice($receipt, $source, $updated, $taxRate);
            $review = $this->actingAs($actor, 'sanctum')->getJson($url)->assertOk()->json();
            $this->assertSame($variance, $review['lines'][0]['assessment']['variance_halalas']);
            $this->assertSame($limit, $review['lines'][0]['assessment']['limit_halalas']);
            $payload = ['context_hash' => $review['context_hash'], 'receipt_item_ids' => [$line->id], 'reason' => 'Verified supplier invoice'];
            $wrongRole = $actor->id === $branchManager->id ? $owner : $branchManager;
            $this->actingAs($wrongRole, 'sanctum')->postJson($url.'/approve', $payload)->assertForbidden();
            $operation = $this->actingAs($actor, 'sanctum')->postJson($url.'/approve', $payload)->assertOk()->json();
            $this->assertSame($variance, $operation['payload']['decisions'][$line->id]['variance_halalas']);
            $this->postJson($url.'/approve', $payload)->assertOk()->assertJsonPath('id', $operation['id']);
            $this->assertValue($receipt, (int) round((float) $updated * 100), 0, 1);
        }
    }

    public function test_standard_price_approval_uses_the_same_tolerance_across_two_partial_receipts(): void
    {
        $branchManager = $this->directActor('branch-manager');
        $brandOwner = $this->directActor('brand-owner');
        $brandManager = $this->directActor('brand-manager');

        foreach ([OrderType::VIA_PURCHASING_OFFICER, OrderType::DIRECT_SUPPLIER] as $path) {
            foreach ([
                ['1000.00', '110.00', '100.002', 5000, 5001, $brandOwner],
                ['3000.00', '320.00', '300.002', 10000, 10001, $brandManager],
            ] as [$lineValue, $firstPrice, $secondPrice, $limit, $above, $owner]) {
                [$order, [$source]] = $this->createOrderWithItems([
                    ['item' => $this->itemA, 'qty' => 10, 'price' => $lineValue / 10],
                ], $path);

            $firstReceipt = $this->directReceive($order, $source, 5);
            $this->directInvoice($firstReceipt, $source, $firstPrice, 0);
            $firstUrl = "/api/v1/purchase/receiving/{$firstReceipt->id}/decisions/price";
            $firstReview = $this->actingAs($branchManager, 'sanctum')->getJson($firstUrl)->assertOk()->json();
            $this->assertSame($limit, $firstReview['lines'][0]['assessment']['variance_halalas']);
            $this->assertSame(['branch-manager'], $firstReview['lines'][0]['assessment']['required_roles']);
            $firstPayload = [
                'context_hash' => $firstReview['context_hash'],
                'receipt_item_ids' => [$firstReceipt->items()->firstOrFail()->id],
                'reason' => 'Reviewed standard purchase tolerance at the approved limit',
            ];
            $this->actingAs($brandOwner, 'sanctum')->postJson($firstUrl.'/approve', $firstPayload)->assertForbidden();
            $this->actingAs($branchManager, 'sanctum')->postJson($firstUrl.'/approve', $firstPayload)->assertOk();

            $secondReceipt = $this->directReceive($order, $source, 5);
            $this->directInvoice($secondReceipt, $source, $secondPrice, 0);
            $secondUrl = "/api/v1/purchase/receiving/{$secondReceipt->id}/decisions/price";
            $secondReview = $this->actingAs($branchManager, 'sanctum')->getJson($secondUrl)->assertOk()->json();
            $this->assertSame($above, $secondReview['lines'][0]['assessment']['variance_halalas']);
            $this->assertSame(['brand-owner', 'brand-manager'], $secondReview['lines'][0]['assessment']['required_roles']);
            $secondPayload = [
                'context_hash' => $secondReview['context_hash'],
                'receipt_item_ids' => [$secondReceipt->items()->firstOrFail()->id],
                'reason' => 'Reviewed standard purchase tolerance above the approved limit',
            ];
            $this->actingAs($branchManager, 'sanctum')->postJson($secondUrl.'/approve', $secondPayload)->assertForbidden();
                $this->actingAs($owner, 'sanctum')->postJson($secondUrl.'/approve', $secondPayload)->assertOk();
            }
        }
    }

    public function test_final_approved_supplier_invoice_price_is_exported_without_rewriting_po_or_audit(): void
    {
        [$order, [$source]] = $this->createOrderWithItems([['item' => $this->itemA, 'qty' => 1, 'price' => '45.00']]);
        $operation = app(PurchaseOrderBridgeService::class)->sync($order);
        $this->assertNotNull($operation);
        $this->assertSame(4500, $operation->payload['purchaseItems'][0]['unitPriceHalalas']);

        $receipt = $this->directReceive($order, $source, 1);
        $this->directInvoice($receipt, $source, '47.25');
        $invoice = $receipt->fresh('invoice')->invoice;
        $this->assertSame('47.25', $invoice->amount_before_tax);
        $this->assertSame('7.09', $invoice->tax_amount);
        $this->assertSame('54.34', $invoice->total_amount);
        $unapprovedExport = $this->exportedFirstPurchaseLine();
        $this->assertSame('45.00', $unapprovedExport['سعر الوحدة (ر.س)'], 'An unapproved invoice price must not change the export.');
        $this->assertSame('45.00', $unapprovedExport['الإجمالي (ر.س)']);

        $priceApprover = $this->directActor('branch-manager');
        $priceReview = $this->actingAs($priceApprover, 'sanctum')
            ->getJson("/api/v1/purchase/receiving/{$receipt->id}/decisions/price")
            ->assertOk()->json();
        $receiptItem = $receipt->items()->firstOrFail();
        $decision = $this->postJson("/api/v1/purchase/receiving/{$receipt->id}/decisions/price/approve", [
            'context_hash' => $priceReview['context_hash'],
            'receipt_item_ids' => [$receiptItem->id],
            'reason' => 'Approved supplier invoice line price',
        ])->assertOk()->json();
        $this->assertSame(Operation::STATUS_APPROVED, $decision['status']);
        $this->assertSame('47.25', $receipt->fresh()->cost_adjustment_meta['invoice_line_prices'][$receiptItem->id]);

        $this->actingAs($this->accountant, 'sanctum')
            ->postJson("/api/v1/operations/{$operation->id}/approve")
            ->assertOk();
        $head = $this->directActor('head');
        $this->actingAs($head, 'sanctum')
            ->postJson("/api/v1/operations/{$operation->id}/final-approve")
            ->assertOk();

        $final = $operation->fresh();
        $this->assertSame(Operation::STATUS_FINAL, $final->status);
        $this->assertSame(5434, (int) $final->amount);
        $this->assertSame(4500, $final->payload['purchaseItems'][0]['unitPriceHalalas']);
        $this->assertEquals(45.00, (float) $source->fresh()->unit_price);

        $approvedExport = $this->exportedFirstPurchaseLine();
        $this->assertSame('47.25', $approvedExport['سعر الوحدة (ر.س)']);
        $this->assertSame('47.25', $approvedExport['الإجمالي (ر.س)']);

        $this->assertSame(4500, $operation->fresh()->payload['purchaseItems'][0]['unitPriceHalalas']);
        $this->assertDatabaseHas('asab_approval_steps', [
            'operation_id' => $operation->id,
            'stage_id' => 'final',
            'actor_user_id' => $head->id,
        ]);
    }

    public function test_mixed_final_receipt_prices_export_authoritative_approved_totals_and_vat(): void
    {
        [$order, [$source]] = $this->createOrderWithItems([['item' => $this->itemA, 'qty' => 2, 'price' => '45.00']]);
        $operation = app(PurchaseOrderBridgeService::class)->sync($order);
        $this->assertNotNull($operation);

        $changedReceipt = $this->directReceive($order, $source, 1);
        $this->directInvoice($changedReceipt, $source, '47.25');
        $unchangedReceipt = $this->directReceive($order, $source, 1);
        $this->directInvoice($unchangedReceipt, $source, '45.00');

        $priceApprover = $this->directActor('branch-manager');
        $priceReview = $this->actingAs($priceApprover, 'sanctum')
            ->getJson("/api/v1/purchase/receiving/{$changedReceipt->id}/decisions/price")
            ->assertOk()->json();
        $changedReceiptItem = $changedReceipt->items()->firstOrFail();
        $this->postJson("/api/v1/purchase/receiving/{$changedReceipt->id}/decisions/price/approve", [
            'context_hash' => $priceReview['context_hash'],
            'receipt_item_ids' => [$changedReceiptItem->id],
            'reason' => 'Approved supplier invoice line price',
        ])->assertOk();

        $this->actingAs($this->accountant, 'sanctum')
            ->postJson("/api/v1/operations/{$operation->id}/approve")
            ->assertOk();
        $head = $this->directActor('head');
        $this->actingAs($head, 'sanctum')
            ->postJson("/api/v1/operations/{$operation->id}/final-approve")
            ->assertOk();

        $final = $operation->fresh();
        $this->assertSame(Operation::STATUS_FINAL, $final->status);
        $this->assertSame(10609, (int) $final->amount);
        $this->assertSame(4500, $final->payload['purchaseItems'][0]['unitPriceHalalas']);
        $this->assertEquals(45.00, (float) $source->fresh()->unit_price);

        $board = $this->actingAs($this->accountant, 'sanctum')
            ->getJson('/api/v1/company/me/purchases')
            ->assertOk()
            ->json();
        $invoice = $board['data'][0]['invoices'][0];
        $this->assertSame(9225, $invoice['linesTotalHalalas']);
        $this->assertEquals(92.25, $invoice['linesTotalSar']);
        $this->assertSame(1384, $invoice['vatHalalas']);
        $this->assertEquals(13.84, $invoice['vatSar']);
        $this->assertSame(10609, $invoice['totalHalalas']);
        $this->assertEquals(106.09, $invoice['totalSar']);
        $this->assertSame('diff', $invoice['match']);
        $this->assertNull($invoice['lines'][0]['unitPriceHalalas']);
        $this->assertNull($invoice['lines'][0]['unitPriceSar']);
        $this->assertSame(9225, $invoice['lines'][0]['totalHalalas']);
        $this->assertSame('diff', $invoice['lines'][0]['lineMatch']['key']);

        $exportRows = array_values(array_filter(
            $this->exportedPurchaseLines(),
            fn (array $row): bool => $row['رقم الفاتورة'] === $invoice['invoiceNumber'],
        ));
        $this->assertCount(2, $exportRows);
        $this->assertSame('47.25', $exportRows[0]['سعر الوحدة (ر.س)']);
        $this->assertSame('1', $exportRows[0]['الكمية']);
        $this->assertSame('47.25', $exportRows[0]['الإجمالي (ر.س)']);
        $this->assertSame('فرق في الكمية', $exportRows[0]['المطابقة']);
        $this->assertSame('45.00', $exportRows[1]['سعر الوحدة (ر.س)']);
        $this->assertSame('1', $exportRows[1]['الكمية']);
        $this->assertSame('45.00', $exportRows[1]['الإجمالي (ر.س)']);
        $this->assertSame('فرق في الكمية', $exportRows[1]['المطابقة']);
        $this->assertSame(92.25, round(array_sum(array_map('floatval', array_column($exportRows, 'الإجمالي (ر.س)'))), 2));
        $this->assertSame(2.0, array_sum(array_map('floatval', array_column($exportRows, 'الكمية'))));

        // Original PO, approval history, and inventory balance remain intact.
        $this->assertSame(4500, $operation->fresh()->payload['purchaseItems'][0]['unitPriceHalalas']);
        $this->assertDatabaseHas('asab_approval_steps', [
            'operation_id' => $operation->id,
            'stage_id' => 'final',
            'actor_user_id' => $head->id,
        ]);
        $this->assertEquals(2.0, (float) BranchInventory::where('branch_id', $this->branch->id)->where('item_id', $this->itemA->id)->value('available_quantity'));
    }

    public function test_direct_excess_is_reserved_until_scoped_owner_decides_combined_price_and_quantity(): void
    {
        [$order, [$source]] = $this->createOrderWithItems([['item' => $this->itemA, 'qty' => 10, 'price' => 100]]);
        $receipt = $this->directReceive($order, $source, 10.4);
        $line = $receipt->items()->firstOrFail();
        $branchManager = $this->directActor('branch-manager');
        $owner = $this->directActor('brand-owner');
        $url = "/api/v1/purchase/receiving/{$receipt->id}/decisions/excess";
        $prior = $this->actingAs($branchManager, 'sanctum')->getJson($url)->assertOk()->json();
        $this->assertSame(4000, $prior['lines'][$line->id]['variance_halalas']);
        $this->directInvoice($receipt, $source, '101.00');
        $review = $this->actingAs($branchManager, 'sanctum')->getJson($url)->assertOk()->json();
        $this->assertSame(5040, $review['lines'][$line->id]['variance_halalas']);
        $payload = ['context_hash' => $review['context_hash'], 'receipt_item_ids' => [$line->id], 'reason' => 'Verified extra quantity'];
        $this->postJson($url.'/approve', array_replace($payload, ['context_hash' => $prior['context_hash']]))
            ->assertConflict()->assertJsonPath('error.code', 'STALE_EXCESS_REVIEW');
        $this->postJson($url.'/approve', $payload)->assertForbidden();

        $this->assertEquals(0.4, $line->fresh()->quantity_excess_reserved);
        $this->assertEquals(10, BranchInventory::where('branch_id', $this->branch->id)->where('item_id', $this->itemA->id)->value('available_quantity'));
        $this->actingAs($owner, 'sanctum')->postJson($url.'/approve', $payload)->assertOk();
        $this->postJson($url.'/approve', $payload)->assertOk();
        $this->assertEquals(0, $line->fresh()->quantity_excess_reserved);
        $this->assertSame(1, InventoryStockMovement::where('idempotency_key', 'excess_release:'.$line->id)->count());
        $this->assertEquals(10.4, BranchInventory::where('branch_id', $this->branch->id)->where('item_id', $this->itemA->id)->value('available_quantity'));
    }

    public function test_direct_tolerance_configuration_is_company_local_and_revisioned(): void
    {
        $admin = $this->directActor('company-admin');
        $payload = ['purchaseTolerance' => ['percentageBasisPoints' => 375, 'capHalalas' => 1500]];
        $url = '/api/v1/company/me/settings';
        $this->actingAs($this->directActor('branch-manager'), 'sanctum')->patchJson($url, $payload)->assertForbidden();
        $this->actingAs($admin, 'sanctum')->patchJson($url, $payload)->assertOk()
            ->assertJsonPath('purchaseTolerance.revision', 1)
            ->assertJsonPath('purchaseTolerance.percentageBasisPoints', 375)
            ->assertJsonPath('purchaseTolerance.capHalalas', 1500);

        $policy = app(PurchaseTolerancePolicy::class);
        $companySettings = $policy->settings($this->company->id);
        $atFifteen = $policy->compare($companySettings, BigDecimal::of('3000'), BigDecimal::of('15.00'));
        $overFifteen = $policy->compare($companySettings, BigDecimal::of('3000'), BigDecimal::of('15.01'));
        $this->assertSame(1500, $atFifteen['limit_halalas']);
        $this->assertSame(['branch-manager'], $atFifteen['required_roles']);
        $this->assertSame(['brand-owner', 'brand-manager'], $overFifteen['required_roles']);

        $other = AsabCompany::create(['name' => 'Other DEC company', 'plan' => 'Basic', 'status' => 'active']);
        $otherSettings = $policy->settings($other->id);
        $this->assertSame(10000, $otherSettings['capHalalas']);
        $this->assertSame(10000, $policy->compare($otherSettings, BigDecimal::of('3000'), BigDecimal::of('100.00'))['limit_halalas']);
    }

    public function test_xt16_company_cap_fifty_requires_scoped_approval_on_both_purchase_paths(): void
    {
        $admin = $this->directActor('company-admin');
        $this->actingAs($admin, 'sanctum')->patchJson('/api/v1/company/me/settings', [
            'purchaseTolerance' => ['percentageBasisPoints' => 500, 'capHalalas' => 5000],
        ])->assertOk();
        $branchManager = $this->directActor('branch-manager');
        $brandOwner = $this->directActor('brand-owner');
        $policy = app(PurchaseTolerancePolicy::class);

        foreach ([OrderType::VIA_PURCHASING_OFFICER, OrderType::DIRECT_SUPPLIER] as $type) {
            foreach ([['305.00', 5000, ['branch-manager']], ['305.001', 5001, ['brand-owner', 'brand-manager']]] as [$price, $variance, $requiredRoles]) {
                [$order, [$source]] = $this->createOrderWithItems([
                    ['item' => $this->itemA, 'qty' => 10, 'price' => '300.00'],
                ], $type);
                $receipt = $this->directReceive($order, $source, 10);
                if ($type === OrderType::DIRECT_SUPPLIER) {
                    $this->directInvoice($receipt, $source, $price, 0);
                } else {
                    $this->invoice($receipt, (float) $price * 10);
                }

                $url = "/api/v1/purchase/receiving/{$receipt->id}/decisions/price";
                $review = $this->actingAs($branchManager, 'sanctum')->getJson($url)->assertOk()->json();
                $assessment = $review['lines'][0]['assessment'];
                $this->assertSame($variance, $assessment['variance_halalas']);
                $this->assertSame(5000, $assessment['limit_halalas']);
                $this->assertSame($requiredRoles, $assessment['required_roles']);
                $payload = [
                    'context_hash' => $review['context_hash'],
                    'receipt_item_ids' => [$receipt->items()->firstOrFail()->id],
                    'reason' => 'XT-16 company cap boundary',
                ];

                if ($variance === 5000) {
                    $this->postJson($url.'/approve', $payload)->assertOk();
                } else {
                    $this->postJson($url.'/approve', $payload)->assertForbidden();
                    $this->actingAs($brandOwner, 'sanctum')->postJson($url.'/approve', $payload)->assertOk();
                }
            }
        }
        $this->assertSame(5000, $policy->settings($this->company->id)['capHalalas']);
    }

    public function test_pur_e2e_12_d_setting_change_preserves_approved_receipt_and_invalidates_open_review(): void
    {
        $manager = $this->directActor('branch-manager');
        $owner = $this->directActor('brand-owner');
        $admin = $this->directActor('company-admin');

        [$firstOrder, [$firstItem]] = $this->createOrderWithItems([['item' => $this->itemA, 'qty' => 1, 'price' => '100.00']]);
        $first = $this->directReceive($firstOrder, $firstItem, 1);
        $this->directInvoice($first, $firstItem, '105.00');
        $firstUrl = "/api/v1/purchase/receiving/{$first->id}/decisions/price";
        $review = $this->actingAs($manager, 'sanctum')->getJson($firstUrl)->assertOk()->json();
        $firstLine = $first->items()->sole()->id;
        $firstDecision = $this->postJson($firstUrl.'/approve', [
            'context_hash' => $review['context_hash'],
            'receipt_item_ids' => [$firstLine],
            'reason' => 'Approved within original five percent limit',
        ])->assertOk()->json('id');

        [$secondOrder, [$secondItem]] = $this->createOrderWithItems([['item' => $this->itemB, 'qty' => 1, 'price' => '100.00']]);
        $second = $this->directReceive($secondOrder, $secondItem, 1);
        $this->directInvoice($second, $secondItem, '105.00');
        $secondUrl = "/api/v1/purchase/receiving/{$second->id}/decisions/price";
        $pending = $this->actingAs($manager, 'sanctum')->getJson($secondUrl)->assertOk()->json();
        $payload = [
            'context_hash' => $pending['context_hash'],
            'receipt_item_ids' => [$second->items()->sole()->id],
            'reason' => 'Reviewed current supplier invoice',
        ];

        $this->actingAs($admin, 'sanctum')->patchJson('/api/v1/company/me/settings', [
            'purchaseTolerance' => ['percentageBasisPoints' => 500, 'capHalalas' => 499],
        ])->assertOk()->assertJsonPath('purchaseTolerance.revision', 1);

        $historical = Operation::withoutGlobalScopes()->findOrFail($firstDecision);
        $this->assertSame(Operation::STATUS_APPROVED, $historical->status);
        $this->assertSame(0, $historical->payload['decisions'][$firstLine]['settings_revision']);
        $this->assertSame(500, $historical->payload['decisions'][$firstLine]['limit_halalas']);
        $this->assertValue($first, 10500, 0, 1);

        $this->actingAs($manager, 'sanctum')->postJson($secondUrl.'/approve', $payload)
            ->assertConflict()->assertJsonPath('error.code', 'STALE_PRICE_REVIEW');
        $current = $this->getJson($secondUrl)->assertOk()
            ->assertJsonPath('lines.0.assessment.settings_revision', 1)
            ->assertJsonPath('lines.0.assessment.limit_halalas', 499)->json();
        $payload['context_hash'] = $current['context_hash'];
        $this->postJson($secondUrl.'/approve', $payload)->assertForbidden();
        $this->assertValue($second, 10000, 500, 1);
        $this->actingAs($owner, 'sanctum')->postJson($secondUrl.'/approve', $payload)->assertOk();
        $this->assertValue($second, 10500, 0, 1);
    }

    public function test_direct_invoice_vat_rounds_aggregate_actual_supplier_lines_once(): void
    {
        [$order, $lines] = $this->createOrderWithItems(array_map(
            fn (Item $item) => ['item' => $item, 'qty' => 1, 'price' => '0.05'],
            [$this->itemA, $this->itemB, $this->itemUnlisted],
        ));
        $this->actingAs($this->manager, 'sanctum')->postJson("/api/v1/purchase/receiving/orders/{$order->id}/start", [
            'items' => array_map(fn (PurchaseOrderItem $line) => [
                'item_id' => $line->id, 'quantity_received' => 1, 'quality' => 'normal',
            ], $lines),
            'document_type' => 'invoice',
            'invoice_data' => [
                'invoice_number' => 'DIRECT-TAX-'.$order->id,
                'invoice_date' => today()->toDateString(),
                'invoice_lines' => array_map(fn (PurchaseOrderItem $line) => [
                    'purchase_order_item_id' => $line->id, 'unit_price' => '0.05',
                ], $lines),
                'tax_rate' => 15,
            ],
        ])->assertCreated();
        $invoice = GoodsReceipt::where('purchase_order_id', $order->id)->firstOrFail()->invoice;
        $this->assertSame('0.15', $invoice->amount_before_tax);
        $this->assertSame('0.02', $invoice->tax_amount);
        $this->assertSame('0.17', $invoice->total_amount);
    }

    public function test_direct_shortage_uses_actual_invoice_and_requires_accountant_then_head_for_erp(): void
    {
        [$order, [$source]] = $this->createOrderWithItems([['item' => $this->itemA, 'qty' => 4, 'price' => 45]]);
        $operation = app(PurchaseOrderBridgeService::class)->sync($order);
        $this->actingAs($this->manager, 'sanctum')->postJson("/api/v1/purchase/receiving/orders/{$order->id}/start", [
            'items' => [['item_id' => $source->id, 'quantity_received' => 3, 'quality' => 'normal']],
            'document_type' => 'invoice',
            'invoice_data' => [
                'invoice_number' => 'DIRECT-SHORT-'.$order->id,
                'invoice_date' => today()->toDateString(),
                'invoice_lines' => [['purchase_order_item_id' => $source->id, 'unit_price' => '45.00']],
                'tax_rate' => 0,
            ],
            'variance' => ['action' => 'accept'],
        ])->assertCreated();
        $receipt = GoodsReceipt::where('purchase_order_id', $order->id)->firstOrFail();
        $this->assertSame('135.00', $receipt->invoice->amount_before_tax);
        $this->assertSame('135.00', $receipt->invoice->final_amount);
        $head = $this->directActor('head');
        $url = '/api/v1/operations/'.$operation->id;
        $this->actingAs($head, 'sanctum')->postJson($url.'/final-approve')->assertConflict();
        $this->postJson($url.'/approve')->assertForbidden();
        $this->actingAs($this->accountant, 'sanctum')->postJson($url.'/approve')->assertOk();
        $selector = ['operationIds' => [$operation->id]];
        $this->assertFalse(app(ErpBatchService::class)->eligible($selector)->exists());
        $this->actingAs($head, 'sanctum')->postJson($url.'/final-approve')->assertOk();
        $this->assertTrue(app(ErpBatchService::class)->eligible($selector)->exists());
        $this->assertSame(13500, $operation->fresh()->amount);
        $this->actingAs($this->manager, 'sanctum')->postJson("/api/v1/purchase/receiving/{$receipt->id}/invoice", [
            'invoice_number' => $receipt->invoice->invoice_number, 'invoice_date' => today()->toDateString(),
            'amount_before_tax' => 170, 'tax_rate' => 0,
        ])->assertConflict()->assertJsonPath('error.code', 'PURCHASE_FINANCIAL_REVIEW_LOCKED');
    }

    public function test_direct_purchase_split_and_mobile_mapping_are_scoped_and_notify_without_approving(): void
    {
        [$order, [$source]] = $this->createOrderWithItems([['item' => $this->itemA, 'qty' => 10, 'price' => 100]]);
        $first = $this->directReceive($order, $source, 6);
        $this->directInvoice($first, $source, '105.00');
        $manager = $this->directActor('branch-manager');
        AsabIdentityMap::create([
            'company_id' => $this->company->id, 'entity_type' => AsabIdentityMap::ENTITY_BRANCH_MANAGER,
            'dashboard_type' => 'asab_user', 'dashboard_id' => $manager->id,
            'legacy_type' => AsabIdentityMap::ENTITY_BRANCH_MANAGER, 'legacy_id' => $this->manager->id,
        ]);
        $price = "/api/v1/purchase/receiving/{$first->id}/decisions/price";
        $review = $this->actingAs($this->manager, 'sanctum')->getJson($price)->assertOk()->json();
        $this->postJson($price.'/approve', ['context_hash' => $review['context_hash'],
            'receipt_item_ids' => [$first->items()->firstOrFail()->id], 'reason' => 'Supplier first invoice'])->assertOk()
            ->assertJsonPath('approved_by_id', $manager->id);

        $second = $this->directReceive($order, $source, 4.3);
        $line = $second->items()->firstOrFail();
        $owner = $this->directActor('brand-owner');
        $outOfScope = $this->directActor('brand-manager');
        $outOfScope->roleAssignments()->update(['brand_ids' => '[]']);
        $quantity = "/api/v1/purchase/receiving/{$second->id}/decisions/excess";
        $this->actingAs($outOfScope, 'sanctum')->getJson($quantity)->assertForbidden();
        $inbox = '/api/v1/purchase/direct-decisions?kind=receipts';
        $this->getJson($inbox)->assertOk()->assertJsonCount(0, 'rows');
        $this->actingAs($owner, 'sanctum')->getJson($inbox)->assertOk()->assertJsonFragment(['id' => $second->id]);
        $review = $this->actingAs($manager, 'sanctum')->getJson($quantity)->assertOk()->json();
        $this->assertSame(6000, $review['lines'][$line->id]['variance_halalas']);
        $this->postJson($quantity.'/approve', ['context_hash' => $review['context_hash'],
            'receipt_item_ids' => [$line->id], 'reason' => 'Split evidence'])->assertForbidden();

        $second->timestamps = false;
        $second->forceFill(['updated_at' => now()->subDays(2)])->save();
        $reminders = app(PurchaseDecisionReminders::class);
        $this->assertSame(1, $reminders->generate($this->company->id));
        $this->assertSame(0, $reminders->generate($this->company->id));
        $this->assertSame($owner->id, AsabNotification::where('type', 'purchase.variance_pending')->where('ref_id', $second->id)->sole()->user_id);
        $this->assertEquals(0.3, $line->fresh()->quantity_excess_reserved);
        $this->assertFalse(InventoryStockMovement::where('idempotency_key', 'excess_release:'.$line->id)->exists());
    }

    public function test_standard_purchase_price_decisions_resolve_scoped_mobile_identities(): void
    {
        foreach (['branch-manager', 'brand-owner', 'brand-manager'] as $role) {
            $dashboardActor = $this->directActor($role);
            $mobileActor = match ($role) {
                'branch-manager' => $this->manager,
                'brand-owner' => BrandOwner::create([
                    'name' => 'Mobile owner', 'email' => uniqid().'@mobile.test',
                    'password' => 'secret123', 'is_active' => true, 'status' => 'active',
                ]),
                'brand-manager' => BrandManager::create([
                    'name' => 'Mobile brand manager', 'email' => uniqid().'@mobile.test',
                    'password' => 'secret123', 'is_active' => true, 'status' => 'active',
                ]),
            };
            $entity = match ($role) {
                'branch-manager' => AsabIdentityMap::ENTITY_BRANCH_MANAGER,
                'brand-owner' => AsabIdentityMap::ENTITY_BRAND_OWNER,
                'brand-manager' => AsabIdentityMap::ENTITY_BRAND_MANAGER,
            };
            AsabIdentityMap::create([
                'company_id' => $this->company->id,
                'entity_type' => $entity,
                'dashboard_type' => 'asab_user',
                'dashboard_id' => $dashboardActor->id,
                'legacy_type' => $entity,
                'legacy_id' => $mobileActor->id,
            ]);

            $receipt = $this->receipt(10, OrderType::VIA_PURCHASING_OFFICER);
            if ($role === 'branch-manager') {
                // The branch manager is the approver for this under-tolerance case.
                $this->invoice($receipt, 310.00);
            }
            $url = "/api/v1/purchase/receiving/{$receipt->id}/decisions/price";
            $review = $this->actingAs($mobileActor, 'sanctum')->getJson($url)->assertOk()->json();
            $this->assertContains($role, $review['actor_roles']);
            $line = $receipt->items()->firstOrFail();
            $approved = $this->actingAs($mobileActor, 'sanctum')->postJson($url.'/approve', [
                'context_hash' => $review['context_hash'],
                'receipt_item_ids' => [$line->id],
                'reason' => 'Authorize the company-scoped standard purchase variance',
            ]);
            $this->assertSame(200, $approved->status(), $approved->getContent());
            $this->assertSame($dashboardActor->id, $approved->json('approved_by_id'));
        }
    }

    public function test_sealed_legacy_standard_procurement_approval_is_read_only_and_currently_scoped(): void
    {
        $receipt = $this->receipt(10, OrderType::VIA_PURCHASING_OFFICER);
        $invoice = $receipt->fresh('invoice')->invoice;
        $line = $receipt->items()->firstOrFail();
        $service = app(\Modules\Purchase\Services\ReceiptPriceApprovalService::class);
        $issuer = $this->procurement('branch', ['branch_ids' => [$this->branch->id]]);
        $operation = $this->createSealedLegacyStandardApproval($receipt, $invoice, $line, $issuer);
        $receipt->refresh();
        $historicalMeta = $receipt->cost_adjustment_meta;
        $historicalPayload = $operation->payload;
        $historicalInvoiceValue = (int) round((float) $invoice->amount_before_tax * 100);
        $historicalMovementValue = (int) InventoryStockMovement::where('source_type', 'goods_receipt')->where('source_id', $receipt->id)->sum('total_cost_halalas');

        $this->assertSame([$line->id], $service->authorizedLines($receipt->fresh(['items', 'purchaseOrder.branch']), $invoice));
        $this->assertSame([$line->id => $historicalInvoiceValue], $service->previousApprovedTargets($receipt->fresh(['items', 'purchaseOrder.branch']), $invoice));
        $this->assertSame($historicalPayload, $operation->fresh()->payload);
        $this->assertSame($historicalMeta, $receipt->fresh()->cost_adjustment_meta);

        // A legacy procurement issuer remains read-only: it cannot mint a new decision.
        $this->actingAs($issuer, 'sanctum')->postJson("/api/v1/purchase/receiving/{$receipt->id}/decisions/price/approve", [
            'context_hash' => $historicalPayload['context_hash'], 'receipt_item_ids' => [$line->id], 'reason' => 'Must remain read-only',
        ])->assertForbidden();
        $this->assertSame(1, Operation::withoutGlobalScopes()->where('source_id', $receipt->id)->where('source_module', 'purchase_price_decision')->count());

        // A later, separate scoped manager grant must not shadow the issuer's historical
        // procurement contract when verifying this sealed Wave5 row.
        AsabUserRole::create([
            'user_id' => $issuer->id, 'role_key' => 'branch-manager', 'scope' => 'branch',
            'branch_ids' => [$this->branch->id],
        ]);
        $this->assertSame(['branch-manager'], app(PurchaseTolerancePolicy::class)->actor($issuer, $this->branch)['roles']);
        $this->assertSame([$line->id], $service->authorizedLines($receipt->fresh(['items', 'purchaseOrder.branch']), $invoice));

        // Current authorization revocation invalidates the old approval without changing its value.
        CompanyUser::where('company_id', $issuer->company_id)->where('user_id', $issuer->id)->update(['status' => 'inactive']);
        $this->assertSame([], $service->authorizedLines($receipt->fresh(['items', 'purchaseOrder.branch']), $invoice));
        $this->assertSame($historicalInvoiceValue, (int) round((float) $receipt->fresh('invoice')->invoice->amount_before_tax * 100));

        // A valid signature from a procurement user in another tenant is still rejected.
        $foreignCompany = AsabCompany::create(['name' => 'Foreign procurement company', 'plan' => 'Basic', 'status' => 'active']);
        $foreignBrand = AsabBrand::create(['company_id' => $foreignCompany->id, 'name' => 'Foreign procurement brand', 'status' => 'active', 'sub_status' => 'active']);
        $foreignBranch = Branch::factory()->create(['asab_company_id' => $foreignCompany->id, 'asab_brand_id' => $foreignBrand->id]);
        $foreignIssuer = $this->procurement('branch', ['branch_ids' => [$foreignBranch->id]], $foreignCompany->id);
        $foreignOperation = $this->createSealedLegacyStandardApproval($receipt, $invoice, $line, $foreignIssuer);
        $receipt->refresh();
        $this->assertSame([], $service->authorizedLines($receipt->fresh(['items', 'purchaseOrder.branch']), $invoice));
        $this->assertSame($historicalInvoiceValue, (int) round((float) $receipt->fresh('invoice')->invoice->amount_before_tax * 100));
        $this->assertSame($historicalMovementValue, (int) InventoryStockMovement::where('source_type', 'goods_receipt')->where('source_id', $receipt->id)->sum('total_cost_halalas'));
        $this->assertSame($foreignOperation->payload, $foreignOperation->fresh()->payload);
    }

    private function createSealedLegacyStandardApproval(GoodsReceipt $receipt, $invoice, $receiptLine, AsabUser $actor): Operation
    {
        $receipt->loadMissing(['items', 'purchaseOrder.branch']);
        $lines = $receipt->items->sortBy('id')->map(fn ($item) => [
            (string) $item->id, (string) $item->item_id, (string) $item->quantity_received,
            (string) $item->quantity_available_posted, (string) $item->quantity_excess_reserved,
            (string) $item->unit_price, $item->excess_status,
        ])->values()->all();
        $receiptHash = hash('sha256', json_encode($lines, JSON_THROW_ON_ERROR));
        $contextHash = hash('sha256', json_encode([
            $receipt->id, $receipt->purchaseOrder->branch->asab_company_id, $receipt->purchaseOrder->branch_id,
            OrderType::VIA_PURCHASING_OFFICER->value, ($receipt->cost_adjustment_meta ?? [])['invoice_price_revision'] ?? 0,
            app(\Modules\Purchase\Services\ReceiptPriceApprovalService::class)->invoiceFacts($invoice), $receiptHash,
        ], JSON_THROW_ON_ERROR));
        $lineValue = (int) round((float) $invoice->amount_before_tax * 100);
        $payload = [
            'context_hash' => $contextHash, 'receipt_item_ids' => [$receiptLine->id],
            'reason' => 'Historical Wave5 procurement approval', 'receipt_hash' => $receiptHash,
            'approved_targets' => [$receiptLine->id => $lineValue],
        ];
        $operation = Operation::create([
            'public_id' => 'PP-LEGACY-'.strtoupper(bin2hex(random_bytes(5))),
            'company_id' => $receipt->purchaseOrder->branch->asab_company_id,
            'branch_id' => $receipt->purchaseOrder->branch_id,
            'module_key' => 'purchases', 'source_module' => 'purchase_price_decision', 'source_id' => $receipt->id,
            'payload' => $payload, 'amount' => $lineValue, 'status' => Operation::STATUS_APPROVED,
            'approved_by_id' => $actor->id, 'approved_at' => now(), 'operation_date' => today(),
        ]);
        $step = ApprovalStep::create([
            'operation_id' => $operation->id, 'stage_id' => 'approved', 'action' => 'approve',
            'actor_user_id' => $actor->id, 'actor_label' => $actor->name,
            'note' => 'Wave5 sealed procurement approval', 'occurred_at' => now(),
        ]);
        $sealMethod = new \ReflectionMethod(\Modules\Purchase\Services\ReceiptPriceApprovalService::class, 'seal');
        $step->update(['meta' => ['provenance_version' => 1, 'seal' => $sealMethod->invoke(
            app(\Modules\Purchase\Services\ReceiptPriceApprovalService::class), $operation->fresh(), $step->fresh(),
        )]]);
        $meta = $receipt->cost_adjustment_meta ?? [];
        $meta['price_approval_id'] = $operation->id;
        $receipt->update(['cost_adjustment_meta' => $meta]);
        return $operation->fresh();
    }

    public function test_direct_refund_and_credit_use_cumulative_line_limit_and_erp_waits_for_head(): void
    {
        [$order, [$source]] = $this->createOrderWithItems([['item' => $this->itemA, 'qty' => 10, 'price' => 100]]);
        $this->directReceive($order, $source, 10);
        $manager = $this->directActor('branch-manager');
        $head = $this->directActor('head');
        $owner = $this->directActor('brand-owner');
        $returns = app(ReturnManagementService::class);
        foreach ([
            [ReturnRequiredAction::CASH_REFUND, 15000, 5000, $manager],
            [ReturnRequiredAction::CREDIT_FUTURE_ORDER, 10001, 5001, $owner],
        ] as [$action, $credit, $cumulativeDifference, $decisionActor]) {
            $return = $returns->createReturn($order, [
                'created_by' => $this->manager->id, 'required_action' => $action->value,
                'items' => [['purchase_order_item_id' => $source->id, 'return_quantity' => 1,
                    'quality_reason' => InspectionQuality::POOR->value]],
            ]);
            $return->update(['status' => ReturnStatus::APPROVED]);
            $line = $return->items()->firstOrFail();
            $url = "/api/v1/purchase/returns/{$return->id}/refund-decision";
            $financials = "/api/v1/purchases/returns/{$return->id}";
            $this->actingAs($this->accountant, 'sanctum')->postJson($financials.'/review')->assertConflict();
            $review = $this->actingAs($manager, 'sanctum')->postJson($url.'/evidence', [
                'document_ref' => 'SUPPLIER-CREDIT-'.$return->id,
                'lines' => [['return_item_id' => $line->id, 'credited_halalas' => $credit]],
            ])->assertOk()->json();
            $this->assertSame($cumulativeDifference, $review['lines'][$source->id]['variance_halalas']);
            $payload = ['context_hash' => $review['context_hash'], 'purchase_order_item_ids' => [$source->id],
                'reason' => 'Compared supplier document to source line'];
            $wrongRole = $decisionActor->id === $manager->id ? $owner : $manager;
            $this->actingAs($wrongRole, 'sanctum')->postJson($url.'/approve', $payload)->assertForbidden();
            $this->actingAs($decisionActor, 'sanctum')->postJson($url.'/approve', $payload)->assertOk();
            $this->postJson($url.'/approve', $payload)->assertOk();
            $movement = InventoryStockMovement::where('idempotency_key', "return_handover:{$return->id}:{$line->id}");
            $this->assertFalse($movement->exists());
            $returns->confirmHandover($return->id, $this->manager->id);
            $returns->confirmHandover($return->id, $this->manager->id);
            $this->assertSame(1, $movement->count());
            $this->actingAs($head, 'sanctum')->postJson($financials.'/final-approve')->assertConflict();
            $this->actingAs($this->accountant, 'sanctum')->postJson($financials.'/review')->assertOk();
            $operation = Operation::withoutGlobalScopes()->where('source_module', 'purchase_return')->where('source_id', $return->id);
            $this->assertFalse($operation->exists());
            $firstFinal = $this->actingAs($head, 'sanctum')->postJson($financials.'/final-approve')->assertOk();
            $this->postJson($financials.'/final-approve', ['notes' => 'Duplicate approval'])
                ->assertOk()
                ->assertJsonPath('approved_by_head_at', $firstFinal->json('approved_by_head_at'));
            $this->postJson($financials.'/return-for-review')->assertConflict()
                ->assertJsonPath('error.code', 'PURCHASE_RETURN_EVIDENCE_LOCKED');
            $creditOperation = $operation->sole();
            $this->assertSame(-$credit, $creditOperation->amount);
            $batch = app(ErpBatchService::class)->export(['operationIds' => [$creditOperation->id]], $head)->sole();
            $this->assertSame(-$credit, $batch->total_amount);
            $this->assertTrue($creditOperation->fresh()->erp_posted);
        }
    }

    public function test_monthly_cost_closure_requires_head_and_approved_inventory_and_replay_preserves_audit(): void
    {
        $head = $this->directActor('head');
        $date = today()->subMonthNoOverflow()->endOfMonth();
        $data = ['branchId' => $this->branch->id, 'itemId' => $this->itemA->id, 'yearMonth' => $date->format('Y-m')];
        $url = '/api/v1/accountant/inventory/monthly-costs';
        $this->actingAs($this->accountant, 'sanctum')->postJson($url.'/recalculate', $data + [
            'openingQty' => 10, 'openingValueHalalas' => 15000, 'status' => 'APPROVED',
        ])->assertForbidden();
        $this->postJson($url.'/approve', $data)->assertForbidden();
        $this->postJson($url.'/recalculate', $data + [
            'openingQty' => 10, 'openingValueHalalas' => 15000,
        ])->assertOk();
        $this->actingAs($head, 'sanctum')->postJson($url.'/approve', $data)->assertConflict()
            ->assertJsonPath('error.code', 'APPROVED_INVENTORY_COUNT_REQUIRED');
        Operation::create([
            'public_id' => 'DEC53-COUNT', 'company_id' => $this->company->id, 'branch_id' => $this->branch->id,
            'module_key' => 'inventory', 'source_module' => 'inventory', 'operation_date' => $date,
            'status' => Operation::STATUS_FINAL, 'amount' => 0, 'payload' => ['items' => [['itemId' => $this->itemA->id, 'actualQty' => 10]]],
        ]);
        $first = $this->postJson($url.'/approve', $data)->assertOk()->json();
        $this->actingAs($this->directActor('head'), 'sanctum')->postJson($url.'/approve', $data)->assertOk()
            ->assertJsonPath('approved_by_id', $head->id)->assertJsonPath('approved_at', $first['approved_at']);
        $this->postJson($url.'/recalculate', $data + ['openingQty' => 1, 'openingValueHalalas' => 1])
            ->assertConflict()->assertJsonPath('error.code', 'COST_PERIOD_CLOSED');
    }

    private function directActor(string $role): AsabUser
    {
        $actor = AsabUser::create([
            'company_id' => $this->company->id, 'name' => $role, 'branch_id' => $this->branch->id,
            'email' => uniqid().'@direct.test', 'password' => 'secret123', 'status' => 'active',
        ]);
        $assignment = match ($role) {
            'branch-manager' => ['scope' => 'branch', 'branch_ids' => [$this->branch->id]],
            'brand-owner', 'brand-manager' => ['scope' => 'brand', 'brand_ids' => [$this->branch->asab_brand_id]],
            default => ['scope' => 'all'],
        };
        AsabUserRole::create(['user_id' => $actor->id, 'role_key' => $role] + $assignment);
        CompanyUser::create(['company_id' => $actor->company_id, 'user_id' => $actor->id, 'role_key' => $role, 'status' => 'active']);

        return $actor;
    }

    private function procurementDecisionMaker(string $role): AsabUser
    {
        $actor = $this->directActor($role);
        AsabUserRole::create(['user_id' => $actor->id, 'role_key' => 'procurement', 'scope' => 'all']);
        CompanyUser::where('company_id', $actor->company_id)->where('user_id', $actor->id)
            ->update(['role_key' => 'procurement']);

        return $actor;
    }

    private function exportedFirstPurchaseLine(): array
    {
        return $this->exportedPurchaseLines()[0];
    }

    /** @return array<int, array<string, string>> */
    private function exportedPurchaseLines(): array
    {
        $export = $this->actingAs($this->accountant, 'sanctum')
            ->get('/api/v1/company/me/purchases/export?format=xlsx')
            ->assertOk();
        $workbook = IOFactory::load($export->baseResponse->getFile()->getPathname());
        try {
            $rows = $workbook->getActiveSheet()->toArray();
            $headings = $rows[0];
            $out = [];
            foreach (array_slice($rows, 1) as $row) {
                $out[] = array_map('strval', array_combine($headings, $row));
            }

            return $out;
        } finally {
            $workbook->disconnectWorksheets();
        }
    }

    private function directReceive(PurchaseOrder $order, PurchaseOrderItem $line, float $quantity): GoodsReceipt
    {
        $this->actingAs($this->manager, 'sanctum')->postJson("/api/v1/purchase/receiving/orders/{$order->id}/start", [
            'items' => [['item_id' => $line->id, 'quantity_received' => $quantity, 'quality' => 'normal']],
            'document_type' => 'delivery_note',
        ])->assertCreated();

        return GoodsReceipt::where('purchase_order_id', $order->id)->latest('id')->firstOrFail();
    }

    private function directInvoice(GoodsReceipt $receipt, PurchaseOrderItem $line, string $price, int $taxRate = 15): void
    {
        $this->actingAs($this->manager, 'sanctum')->postJson("/api/v1/purchase/receiving/{$receipt->id}/invoice", [
            'invoice_number' => 'DIRECT-'.$receipt->id, 'invoice_date' => today()->toDateString(),
            'invoice_lines' => [['purchase_order_item_id' => $line->id, 'unit_price' => $price]],
            'tax_rate' => $taxRate,
        ])->assertCreated();
    }

    public function test_price_cross_receipt_revoke_copied_provenance_and_restricted_platform_are_denied(): void
    {
        $receiptA = $this->receipt();
        $receiptB = $this->receipt();
        $actor = $this->procurementDecisionMaker('brand-owner');

        // 1. Cross-receipt revoke must 404 and leave receiptA decision intact
        $opA = $this->approve($receiptA, $actor);
        $this->actingAs($actor, 'sanctum')
            ->postJson("/api/v1/procurement/receiving/{$receiptB->id}/price-approvals/{$opA->id}/revoke", [
                'reason' => 'Cross-receipt revoke attempt',
            ])
            ->assertNotFound();
        $this->assertSame(Operation::STATUS_APPROVED, $opA->fresh()->status);
        $this->assertValue($receiptA, 35000, 0);

        // 2. Copied provenance pointer (pointing receiptB meta to receiptA's valid Operation) must fail closed
        $metaB = $receiptB->fresh()->cost_adjustment_meta ?? [];
        $metaB['price_approval_id'] = $opA->id;
        $receiptB->update(['cost_adjustment_meta' => $metaB]);
        $this->invoice($receiptB, 350);
        $this->assertValue($receiptB, 30000, 5000);

        // 3. Restricted platform actor (company_id = null, branch scope pointing elsewhere) must be denied
        $otherBranch = Branch::factory()->create(['asab_company_id' => $this->company->id]);
        $restrictedPlatform = $this->procurement('branch', ['branch_ids' => [$otherBranch->id]]);
        $restrictedPlatform->update(['company_id' => null]);
        $this->actingAs($restrictedPlatform, 'sanctum')
            ->getJson("/api/v1/procurement/receiving/{$receiptB->id}/price-review")
            ->assertForbidden();
    }
}
