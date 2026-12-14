<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Admin\Models\ApprovalStep;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CashCustody;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\ErpBatch;
use Modules\Admin\Models\Operation;
use Modules\Branch\Models\Branch;
use Modules\Inventory\Models\InventoryStockMovement;
use Modules\Purchase\Models\BranchInventory;
use Modules\Purchase\Models\BranchItem;
use Modules\Purchase\Models\Item;
use Tests\TestCase;

/**
 * Wave 8 XT-39:
 * Verifies BOTH winning orderings of conflicting concurrent decisions
 * (final-approve wins vs reject wins) with full before/after stock & cash
 * reconciliation and zero side effects from the rejected concurrent decision.
 */
class Wave8Xt39ConflictReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $company;

    private Branch $branch;

    private AsabUser $accountant;

    private AsabUser $headA;

    private AsabUser $headB;

    private Item $item;

    private CashCustody $custody;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = AsabCompany::create([
            'name' => 'Wave 8 XT39 Co',
            'plan' => 'Professional',
            'status' => 'active',
        ]);
        $brand = AsabBrand::create([
            'company_id' => $this->company->id,
            'name' => 'Wave 8 XT39 Brand',
            'sub_status' => 'active',
            'status' => 'active',
        ]);
        $this->branch = Branch::factory()->create([
            'name' => 'XT39 Branch',
            'asab_brand_id' => $brand->id,
            'asab_company_id' => $this->company->id,
        ]);

        $this->accountant = $this->makeUser('xt39-acc', 'accountant');
        $this->headA = $this->makeUser('xt39-head-a', 'head');
        $this->headB = $this->makeUser('xt39-head-b', 'head');

        $this->item = Item::create(['name' => 'XT39 Milk', 'code' => 'XT39-MLK', 'unit_of_measurement' => 'L']);
        BranchItem::create(['branch_id' => $this->branch->id, 'item_id' => $this->item->id, 'quantity' => 50, 'unit_price' => 10]);
        BranchInventory::create(['branch_id' => $this->branch->id, 'item_id' => $this->item->id, 'available_quantity' => 50]);

        $this->custody = CashCustody::create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'custodian_id' => $this->accountant->id,
            'custodian_name' => $this->accountant->name,
            'amount' => 500000,
            'used' => 0,
            'status' => 'normal',
        ]);
    }

    public function test_xt39_ordering_one_final_approve_wins_and_conflicting_reject_has_zero_side_effects(): void
    {
        $op = $this->makeApprovedOperation('waste', 4200);

        $beforeStock = (float) BranchInventory::where('branch_id', $this->branch->id)->where('item_id', $this->item->id)->value('available_quantity');
        $beforeMovements = InventoryStockMovement::count();
        $beforeCashRemaining = (int) $this->custody->amount - (int) $this->custody->used;

        // Winner: Head A final-approves (200)
        $this->actingAs($this->headA, 'sanctum')
            ->withHeaders(['Idempotency-Key' => 'xt39-o1-approve'])
            ->postJson('/api/v1/company/me/operations/'.$op->id.'/final-approve')
            ->assertOk();

        // Loser: Head B attempts conflicting reject (409)
        $this->actingAs($this->headB, 'sanctum')
            ->postJson('/api/v1/company/me/operations/'.$op->id.'/reject', [
                'reason' => 'XT39 late conflicting reject',
            ])
            ->assertStatus(409);

        $fresh = $op->fresh();
        $this->assertSame(Operation::STATUS_FINAL, $fresh->status);
        $this->assertNull($fresh->reject_reason);
        $this->assertSame(1, ApprovalStep::where('operation_id', $op->id)->where('stage_id', 'final')->count());
        $this->assertSame(0, ApprovalStep::where('operation_id', $op->id)->where('stage_id', 'rejected')->count());
        $this->assertSame(1, ErpBatch::where('company_id', $this->company->id)->where('status', 'ready')->count());

        // Before/after stock & cash reconciliation
        $afterStock = (float) BranchInventory::where('branch_id', $this->branch->id)->where('item_id', $this->item->id)->value('available_quantity');
        $afterCashRemaining = (int) $this->custody->fresh()->amount - (int) $this->custody->fresh()->used;
        $this->assertEquals($beforeStock, $afterStock);
        $this->assertSame($beforeMovements, InventoryStockMovement::count());
        $this->assertSame($beforeCashRemaining, $afterCashRemaining);
    }

    public function test_xt39_ordering_two_reject_wins_and_conflicting_final_approve_has_zero_side_effects(): void
    {
        $op = $this->makeApprovedOperation('waste', 4200);

        $beforeStock = (float) BranchInventory::where('branch_id', $this->branch->id)->where('item_id', $this->item->id)->value('available_quantity');
        $beforeMovements = InventoryStockMovement::count();
        $beforeCashRemaining = (int) $this->custody->amount - (int) $this->custody->used;
        $beforeBatches = ErpBatch::count();

        // Winner: Head B rejects (200)
        $this->actingAs($this->headB, 'sanctum')
            ->postJson('/api/v1/company/me/operations/'.$op->id.'/reject', [
                'reason' => 'XT39 winning reject',
            ])
            ->assertOk();

        // Loser: Head A attempts conflicting final-approve (409)
        $this->actingAs($this->headA, 'sanctum')
            ->withHeaders(['Idempotency-Key' => 'xt39-o2-approve'])
            ->postJson('/api/v1/company/me/operations/'.$op->id.'/final-approve')
            ->assertStatus(409);

        $fresh = $op->fresh();
        $this->assertSame(Operation::STATUS_PENDING, $fresh->status);
        $this->assertTrue(
            ApprovalStep::where('operation_id', $op->id)
                ->where('note', 'like', '%XT39 winning reject%')
                ->exists()
        );
        $this->assertFalse((bool) $fresh->erp_posted);
        $this->assertSame($beforeBatches, ErpBatch::count());
        $this->assertSame(0, ApprovalStep::where('operation_id', $op->id)->where('stage_id', 'final')->count());
        $this->assertSame(0, ApprovalStep::where('operation_id', $op->id)->where('stage_id', 'erp')->count());

        // Attempting to export the rejected operation to ERP fails closed (422)
        $this->actingAs($this->headA, 'sanctum')
            ->withHeaders(['Idempotency-Key' => 'xt39-o2-erp'])
            ->postJson('/api/v1/erp/batches', ['operationIds' => [$op->id]])
            ->assertStatus(422);

        // Before/after stock & cash reconciliation: zero side effects
        $afterStock = (float) BranchInventory::where('branch_id', $this->branch->id)->where('item_id', $this->item->id)->value('available_quantity');
        $afterCashRemaining = (int) $this->custody->fresh()->amount - (int) $this->custody->fresh()->used;
        $this->assertEquals($beforeStock, $afterStock);
        $this->assertSame($beforeMovements, InventoryStockMovement::count());
        $this->assertSame($beforeCashRemaining, $afterCashRemaining);
    }

    private function makeApprovedOperation(string $module, int $amount): Operation
    {
        $op = Operation::create([
            'public_id' => 'W8-XT39-'.strtoupper(Str::random(6)),
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'module_key' => $module,
            'amount' => $amount,
            'match' => 'exact',
            'status' => Operation::STATUS_PENDING,
            'erp_posted' => false,
            'operation_date' => '2026-12-14 12:00:00',
        ]);

        $this->actingAs($this->accountant, 'sanctum')
            ->postJson('/api/v1/company/me/operations/'.$op->id.'/approve')
            ->assertOk();

        return $op->fresh();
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
