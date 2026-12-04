<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Admin\Models\AsabBrand;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\AuditLog;
use Modules\Admin\Models\CompanyUser;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\Inventory\Models\InventoryStockMovement;
use Modules\Purchase\Enums\OrderStatus;
use Modules\Purchase\Enums\OrderType;
use Modules\Purchase\Enums\ReturnRequiredAction;
use Modules\Purchase\Enums\ReturnStatus;
use Modules\Purchase\Models\BranchInventory;
use Modules\Purchase\Models\BranchItem;
use Modules\Purchase\Models\Item;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Models\PurchaseOrderItem;
use Modules\Purchase\Models\ReturnOrder;
use Modules\Purchase\Models\ReturnOrderItem;
use Modules\Supplier\Models\Supplier;
use Tests\TestCase;

/**
 * Package P11 (CA-21 / A4-06-A / 10F-R01 / 10F-R02):
 * Separation of purchase-return financial approval:
 * - Accountant reviews (`reviewed_by_accountant`)
 * - Head Accountant final-approves (`approved_by_head`) and can return-for-review (`pending_review`)
 * - Company Admin alone is denied all financial mutation endpoints on both route aliases
 * - Legitimate CA reads (`GET /company/me/purchases/returns`) and valid mixed-role grants remain intact
 */
class PurchaseReturnP11SeparationTest extends TestCase
{
    use RefreshDatabase;

    private AsabCompany $companyA;
    private AsabCompany $companyB;
    private Branch $branchA1;
    private Branch $branchA2;
    private Branch $branchB1;
    private Supplier $supplier;
    private Item $item;
    private AsabUser $companyAdminA;
    private AsabUser $accountantA;
    private AsabUser $scopedAccountantA1;
    private AsabUser $headA;
    private AsabUser $mixedCaAccA;
    private AsabUser $mixedAccHeadA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->companyA = AsabCompany::create([
            'name' => 'P11 Co A',
            'plan' => 'Enterprise',
            'status' => 'active',
        ]);
        $this->companyB = AsabCompany::create([
            'name' => 'P11 Co B',
            'plan' => 'Enterprise',
            'status' => 'active',
        ]);

        $brandA = AsabBrand::create([
            'company_id' => $this->companyA->id,
            'name' => 'Brand A',
            'abbr' => 'BRA',
            'sub_status' => 'active',
            'status' => 'active',
        ]);
        $brandB = AsabBrand::create([
            'company_id' => $this->companyB->id,
            'name' => 'Brand B',
            'abbr' => 'BRB',
            'sub_status' => 'active',
            'status' => 'active',
        ]);

        $this->branchA1 = Branch::factory()->create([
            'asab_company_id' => $this->companyA->id,
            'asab_brand_id' => $brandA->id,
        ]);
        $this->branchA2 = Branch::factory()->create([
            'asab_company_id' => $this->companyA->id,
            'asab_brand_id' => $brandA->id,
        ]);
        $this->branchB1 = Branch::factory()->create([
            'asab_company_id' => $this->companyB->id,
            'asab_brand_id' => $brandB->id,
        ]);

        $this->supplier = Supplier::create([
            'name' => 'P11 Supplier',
            'email' => 'p11-sup@test.local',
            'password' => 'secret123',
            'is_active' => true,
        ]);
        $this->item = Item::create(['name' => 'P11 Item', 'unit' => 'kg', 'is_active' => true]);

        BranchItem::create(['branch_id' => $this->branchA1->id, 'item_id' => $this->item->id, 'price' => 25.00, 'quantity' => 10]);
        BranchInventory::create(['branch_id' => $this->branchA1->id, 'item_id' => $this->item->id, 'available_quantity' => 10]);

        $this->companyAdminA = $this->makeUser($this->companyA, 'CA Only', 'ca@p11.test', ['company-admin']);
        $this->accountantA = $this->makeUser($this->companyA, 'Accountant A', 'acc@p11.test', ['accountant']);
        $this->scopedAccountantA1 = $this->makeUser($this->companyA, 'Scoped Acc A1', 'acc-a1@p11.test', ['accountant'], 'branch', [$this->branchA1->id]);
        $this->headA = $this->makeUser($this->companyA, 'Head A', 'head@p11.test', ['head']);
        $this->mixedCaAccA = $this->makeUser($this->companyA, 'Mixed CA+Acc', 'ca-acc@p11.test', ['company-admin', 'accountant']);
        $this->mixedAccHeadA = $this->makeUser($this->companyA, 'Mixed Acc+Head', 'acc-head@p11.test', ['accountant', 'head']);
    }

    private function makeUser(
        AsabCompany $company,
        string $name,
        string $email,
        array $roles,
        string $scope = 'all',
        array $branchIds = []
    ): AsabUser {
        $user = AsabUser::create([
            'company_id' => $company->id,
            'name' => $name,
            'email' => $email,
            'password' => 'secret123',
            'status' => 'active',
        ]);
        foreach ($roles as $role) {
            AsabUserRole::create([
                'user_id' => $user->id,
                'role_key' => $role,
                'scope' => $scope,
                'branch_ids' => $branchIds ?: null,
            ]);
        }
        CompanyUser::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'role_key' => $roles[0],
            'status' => 'active',
        ]);

        return $user;
    }

    private function makeReturnOrder(Branch $branch, string $financialStatus = 'pending_review'): ReturnOrder
    {
        $manager = BranchManager::where('branch_id', $branch->id)->first()
            ?? BranchManager::factory()->create(['branch_id' => $branch->id]);
        $po = PurchaseOrder::factory()->create([
            'order_number' => 'PO-'.Str::upper(Str::random(6)),
            'branch_id' => $branch->id,
            'supplier_id' => $this->supplier->id,
            'requested_by' => $manager->id,
            'order_type' => OrderType::VIA_PURCHASING_OFFICER,
            'status' => OrderStatus::CLOSED,
            'subtotal' => 250.00,
            'total_amount' => 250.00,
        ]);

        return ReturnOrder::create([
            'return_number' => 'RET-'.Str::upper(Str::random(6)),
            'purchase_order_id' => $po->id,
            'supplier_id' => $this->supplier->id,
            'branch_id' => $branch->id,
            'created_by' => $manager->id,
            'return_date' => now(),
            'status' => ReturnStatus::PENDING,
            'required_action' => ReturnRequiredAction::CASH_REFUND,
            'total_return_amount' => 50.00,
            'financial_status' => $financialStatus,
        ]);
    }

    public function test_company_admin_only_is_denied_on_both_aliases_with_zero_mutation_and_keeps_read(): void
    {
        $ret = $this->makeReturnOrder($this->branchA1);

        // CA-only keeps legitimate read on /company/me/purchases/returns
        $this->actingAs($this->companyAdminA, 'sanctum')
            ->getJson('/api/v1/company/me/purchases/returns')
            ->assertOk();

        foreach (['/api/v1/purchases/returns', '/api/v1/company/me/purchases/returns'] as $prefix) {
            $this->actingAs($this->companyAdminA, 'sanctum')
                ->postJson("{$prefix}/{$ret->id}/review", ['notes' => 'CA attempt'])
                ->assertStatus(403)
                ->assertJsonPath('error.code', 'WRONG_ROLE');

            $this->actingAs($this->companyAdminA, 'sanctum')
                ->postJson("{$prefix}/{$ret->id}/final-approve", ['notes' => 'CA attempt'])
                ->assertStatus(403)
                ->assertJsonPath('error.code', 'WRONG_ROLE');

            $this->actingAs($this->companyAdminA, 'sanctum')
                ->postJson("{$prefix}/{$ret->id}/return-for-review", ['notes' => 'CA attempt'])
                ->assertStatus(403)
                ->assertJsonPath('error.code', 'WRONG_ROLE');
        }

        $ret->refresh();
        $this->assertSame('pending_review', $ret->financial_status);
        $this->assertNull($ret->reviewed_by_accountant_id);
        $this->assertNull($ret->approved_by_head_id);
        $this->assertNull($ret->financial_notes);
    }

    public function test_accountant_and_head_role_separation_sequence_and_state_guards_on_both_aliases(): void
    {
        foreach (['/api/v1/purchases/returns', '/api/v1/company/me/purchases/returns'] as $prefix) {
            $ret = $this->makeReturnOrder($this->branchA1);

            // Head cannot review; Accountant cannot final-approve or return-for-review
            $this->actingAs($this->headA, 'sanctum')
                ->postJson("{$prefix}/{$ret->id}/review")
                ->assertStatus(403)
                ->assertJsonPath('error.code', 'WRONG_ROLE');

            $this->actingAs($this->accountantA, 'sanctum')
                ->postJson("{$prefix}/{$ret->id}/final-approve")
                ->assertStatus(403)
                ->assertJsonPath('error.code', 'WRONG_ROLE');

            $this->actingAs($this->accountantA, 'sanctum')
                ->postJson("{$prefix}/{$ret->id}/return-for-review")
                ->assertStatus(403)
                ->assertJsonPath('error.code', 'WRONG_ROLE');

            // Head cannot return-for-review when already pending_review
            $this->actingAs($this->headA, 'sanctum')
                ->postJson("{$prefix}/{$ret->id}/return-for-review")
                ->assertStatus(409)
                ->assertJsonPath('error.code', 'INVALID_FINANCIAL_STATUS');

            // Head cannot final-approve before accountant review
            $this->actingAs($this->headA, 'sanctum')
                ->postJson("{$prefix}/{$ret->id}/final-approve")
                ->assertStatus(409)
                ->assertJsonPath('error.code', 'FINANCIAL_REVIEW_REQUIRED');

            // Accountant reviews
            $this->actingAs($this->accountantA, 'sanctum')
                ->postJson("{$prefix}/{$ret->id}/review", ['notes' => 'Acc ok'])
                ->assertOk();

            $ret->refresh();
            $this->assertSame('reviewed_by_accountant', $ret->financial_status);
            $this->assertSame($this->accountantA->id, $ret->reviewed_by_accountant_id);
            $this->assertNotNull($ret->reviewed_by_accountant_at);

            // Duplicate review blocked with 409 without overwriting notes
            $this->actingAs($this->accountantA, 'sanctum')
                ->postJson("{$prefix}/{$ret->id}/review", ['notes' => 'Duplicate overwrite'])
                ->assertStatus(409)
                ->assertJsonPath('error.code', 'INVALID_FINANCIAL_STATUS');

            $ret->refresh();
            $this->assertSame('Acc ok', $ret->financial_notes);

            // Head final-approves
            $this->actingAs($this->headA, 'sanctum')
                ->postJson("{$prefix}/{$ret->id}/final-approve", ['notes' => 'Head ok'])
                ->assertOk();

            $ret->refresh();
            $this->assertSame('approved_by_head', $ret->financial_status);
            $this->assertSame($this->headA->id, $ret->approved_by_head_id);
            $this->assertNotNull($ret->approved_by_head_at);

            // Duplicate final-approve and post-approval review blocked with 409
            $this->actingAs($this->headA, 'sanctum')
                ->postJson("{$prefix}/{$ret->id}/final-approve", ['notes' => 'Dup final'])
                ->assertStatus(409)
                ->assertJsonPath('error.code', 'FINANCIAL_REVIEW_REQUIRED');

            $this->actingAs($this->accountantA, 'sanctum')
                ->postJson("{$prefix}/{$ret->id}/review", ['notes' => 'Late review'])
                ->assertStatus(409)
                ->assertJsonPath('error.code', 'INVALID_FINANCIAL_STATUS');

            $ret->refresh();
            $this->assertSame('approved_by_head', $ret->financial_status);
            $this->assertSame('Head ok', $ret->financial_notes);

            // Head return-for-review after approved_by_head preserved (10F-02)
            $this->actingAs($this->headA, 'sanctum')
                ->postJson("{$prefix}/{$ret->id}/return-for-review", ['notes' => 'Needs recheck'])
                ->assertOk();

            $ret->refresh();
            $this->assertSame('pending_review', $ret->financial_status);
            $this->assertSame('Needs recheck', $ret->financial_notes);

            // Physical inventory & movements untouched
            $this->assertSame(10.0, (float) BranchInventory::where('branch_id', $this->branchA1->id)->where('item_id', $this->item->id)->value('available_quantity'));
            $this->assertSame(10.0, (float) BranchItem::where('branch_id', $this->branchA1->id)->where('item_id', $this->item->id)->value('quantity'));
            $this->assertSame(0, InventoryStockMovement::count());
        }

        // Audit logs recorded on both aliases
        $this->assertGreaterThanOrEqual(6, AuditLog::count());
    }

    public function test_valid_mixed_role_grants_and_idempotency_replay_are_preserved(): void
    {
        $ret1 = $this->makeReturnOrder($this->branchA1);

        // Mixed CA + Accountant can review (cannot final-approve)
        $idemReview = (string) Str::uuid();
        $this->actingAs($this->mixedCaAccA, 'sanctum')
            ->postJson("/api/v1/purchases/returns/{$ret1->id}/review", ['notes' => 'Mixed CA+Acc'], ['Idempotency-Key' => $idemReview])
            ->assertOk();

        // Idempotent replay on shared alias returns 200 without 409 state error
        $this->actingAs($this->mixedCaAccA, 'sanctum')
            ->postJson("/api/v1/purchases/returns/{$ret1->id}/review", ['notes' => 'Mixed CA+Acc'], ['Idempotency-Key' => $idemReview])
            ->assertOk();

        $this->actingAs($this->mixedCaAccA, 'sanctum')
            ->postJson("/api/v1/purchases/returns/{$ret1->id}/final-approve")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'WRONG_ROLE');

        // Mixed Accountant + Head preserves current policy (BD-09/13 policy hold: no new distinct-human rule)
        $ret2 = $this->makeReturnOrder($this->branchA1);
        $this->actingAs($this->mixedAccHeadA, 'sanctum')
            ->postJson("/api/v1/company/me/purchases/returns/{$ret2->id}/review")
            ->assertOk();
        $this->actingAs($this->mixedAccHeadA, 'sanctum')
            ->postJson("/api/v1/company/me/purchases/returns/{$ret2->id}/final-approve")
            ->assertOk();

        $ret2->refresh();
        $this->assertSame('approved_by_head', $ret2->financial_status);
    }

    public function test_cross_branch_and_cross_company_returns_are_denied(): void
    {
        $retOtherBranch = $this->makeReturnOrder($this->branchA2);
        $retForeignCompany = $this->makeReturnOrder($this->branchB1);

        foreach ([$retOtherBranch, $retForeignCompany] as $target) {
            $this->actingAs($this->scopedAccountantA1, 'sanctum')
                ->postJson("/api/v1/company/me/purchases/returns/{$target->id}/review")
                ->assertStatus(404);

            $target->refresh();
            $this->assertSame('pending_review', $target->financial_status);
        }

        $this->actingAs($this->headA, 'sanctum')
            ->postJson("/api/v1/purchases/returns/{$retForeignCompany->id}/final-approve")
            ->assertStatus(404);
    }
}
