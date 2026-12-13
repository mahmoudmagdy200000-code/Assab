<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Admin\Models\AsabSupplier;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\AsabUserRole;
use Modules\Admin\Models\CompanyUser;
use Modules\Admin\Models\Operation;
use Modules\Admin\Services\ExpenseBridgeService;
use Modules\Cashier\Models\Cashier;
use Modules\Custody\Models\CustodyTransaction;
use Modules\Custody\Models\PersonalLedgerTransaction;
use Modules\Custody\Services\CustodyBalanceService;
use Modules\Expense\Models\Category;
use Modules\Expense\Models\Expense;
use Modules\Expense\Models\Supplier;
use Modules\Shift\Models\CashierShift;
use Modules\Shift\Models\Shift;
use Modules\Shift\Services\ShiftReportRevisionService;
use Tests\Concerns\BuildsExpenseTenantFixtures;
use Tests\TestCase;

/**
 * Wave 5 Day 8 Custody, Replenishment & Expenses behavioral verification:
 *   - AC-23: Accountant cannot change total_sales (COR-05) or approve an expense (EXP-06).
 *   - AC-32: Expense paid from custody during a shift has zero effect on shift drawer / expected cash (SAL-06, EXP-01).
 *   - XT-09: End-to-end Day 8 flow: custody funding 500 -> receipt confirmation, rejection + resubmit,
 *            prior authorization, single & grouped invoices totaling 75, delegated cashier within branch only,
 *            conflicting owner/brand-manager decision -> single terminal decision, accountant blocked, 425 once,
 *            no drawer effect.
 */
class Wave5CustodyExpensesTest extends TestCase
{
    use BuildsExpenseTenantFixtures;
    use RefreshDatabase;

    private AsabUser $accountant;

    private Cashier $cashier;

    private Supplier $supplier;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('PRAGMA defer_foreign_keys = ON');
        $this->buildExpenseTenants();

        $this->accountant = AsabUser::create([
            'company_id' => $this->companyA->id,
            'name' => 'Accountant A',
            'email' => 'acc-w5@tenant.test',
            'password' => 'secret-password',
            'status' => 'active',
        ]);
        AsabUserRole::create([
            'user_id' => $this->accountant->id,
            'role_key' => 'accountant',
            'scope' => 'branch',
            'branch_ids' => [$this->branchA1->id],
        ]);
        CompanyUser::create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->accountant->id,
            'role_key' => 'accountant',
            'status' => 'active',
        ]);

        $this->cashier = Cashier::factory()->create([
            'branch_id' => $this->branchA1->id,
            'created_by' => $this->bmA1->id,
        ]);

        $this->supplier = Supplier::create([
            'branch_manager_id' => $this->bmA1->id,
            'name' => 'مورد اختبار',
            'phone' => '0500000123',
        ]);
        AsabSupplier::create([
            'company_id' => $this->companyA->id,
            'brand_id' => $this->brandA1->id,
            'name' => $this->supplier->name,
            'status' => 'active',
        ])->forceFill(['legacy_supplier_id' => $this->supplier->id])->save();

        $this->category = Category::create([
            'branch_manager_id' => $this->bmA1->id,
            'name' => 'تشغيل',
        ]);
    }

    private function custodyBalance(): float
    {
        return app(CustodyBalanceService::class)->getCustodyBalance($this->bmA1->id, $this->branchA1->id);
    }

    public function test_ac23_accountant_cannot_change_total_sales_or_approve_expense(): void
    {
        $template = Shift::factory()->create([
            'branch_id' => $this->branchA1->id,
            'start_time' => '08:00:00',
            'end_time' => '16:00:00',
        ]);
        $shift = CashierShift::withoutEvents(fn () => CashierShift::factory()->completed()->create([
            'cashier_id' => $this->cashier->id,
            'shift_id' => $template->id,
            'shift_date' => today()->toDateString(),
            'total_sales' => '500.00',
            'card_payments' => '0.00',
            'cash_collected' => 500.00,
            'opening_balance' => '0.00',
        ]));
        app(ShiftReportRevisionService::class)->recordCashierRevision($shift, 'cashier', $this->cashier->id);

        // 1. Accountant attempts to change total_sales -> 422 GROSS_SALES_MODIFICATION_PROHIBITED
        $this->actingAs($this->accountant, 'sanctum')
            ->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
            ->postJson("/api/v1/company/me/shifts/{$shift->id}/corrections", [
                'expected_revision' => 1,
                'reason' => 'Trying to alter total sales',
                'changes' => [
                    'total_sales' => '450.00',
                ],
                'operation_id' => (string) Str::uuid(),
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'GROSS_SALES_MODIFICATION_PROHIBITED');

        $this->assertSame('500.00', (string) $shift->fresh()->total_sales);

        // 2. Accountant attempts to approve a bridged expense -> 409 EXPENSE_DECISION_NOT_AUTHORIZED
        $expense = Expense::create([
            'branch_manager_id' => $this->bmA1->id,
            'expense_type' => 'quick_cash',
            'status' => 'pending',
            'submitted_at' => now(),
            'total_amount' => 100.00,
            'net_amount' => 100.00,
            'vat_amount' => 0.00,
            'payment_method' => 'supplier',
        ]);
        $op = app(ExpenseBridgeService::class)->sync($expense);
        $this->assertNotNull($op);

        $this->actingAs($this->accountant, 'sanctum')
            ->postJson("/api/v1/company/me/operations/{$op->id}/approve")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'EXPENSE_DECISION_NOT_AUTHORIZED');

        $this->assertSame('pending', $expense->fresh()->status);
        $this->assertSame(Operation::STATUS_PENDING, $op->fresh()->status);
    }

    public function test_ac32_expense_from_custody_during_shift_has_no_drawer_effect(): void
    {
        CustodyTransaction::create([
            'branch_manager_id' => $this->bmA1->id,
            'branch_id' => $this->branchA1->id,
            'type' => 'Cash Transfer',
            'amount' => 1000.00,
            'is_cash_in' => true,
            'transaction_date' => now(),
        ]);

        $template = Shift::factory()->create([
            'branch_id' => $this->branchA1->id,
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
        ]);
        $shift = CashierShift::withoutEvents(fn () => CashierShift::factory()->completed()->create([
            'cashier_id' => $this->cashier->id,
            'shift_id' => $template->id,
            'shift_date' => today()->toDateString(),
            'total_sales' => '500.00',
            'card_payments' => '0.00',
            'cash_collected' => 500.00,
            'opening_balance' => '0.00',
            'variance' => '0.00',
        ]));

        $res = $this->actingAs($this->bmA1, 'sanctum')
            ->postJson('/api/branch-manager/expenses/quick-cash', [
                'expense_date' => now()->toDateString(),
                'expense_name' => 'مصروف عهدة أثناء الشفت',
                'total_amount' => 200,
                'payment_method' => 'custody',
                'is_draft' => false,
                'items' => [['title' => 'بند', 'amount' => 200]],
            ])
            ->assertSuccessful();

        $expenseId = (string) $res->json('data.id');
        $this->actingAs($this->ownerA1, 'sanctum')
            ->postJson("/api/brand-owner/expenses/{$expenseId}/approve")
            ->assertOk();

        $this->assertEqualsWithDelta(800.0, $this->custodyBalance(), 0.001);

        $freshShift = $shift->fresh();
        $this->assertSame('500.00', (string) $freshShift->total_sales);
        $this->assertEquals(500.0, (float) $freshShift->cash_collected);
        $this->assertSame('0.00', (string) $freshShift->variance);
        $this->assertSame(0, DB::table('cashier_custody_transactions')->count());
        $this->assertSame(0, PersonalLedgerTransaction::count());
    }

    public function test_xt09_end_to_end_custody_funding_expenses_delegation_and_authority(): void
    {
        Storage::fake('public');
        Storage::fake('local');

        // 1. Fund 500: request -> reject -> resubmit same request -> approve -> execute -> confirm receipt
        $reqRes = $this->actingAs($this->bmA1, 'sanctum')
            ->postJson('/api/custody/request-cashin', [
                'requestedAmount' => 500,
                'purpose' => 'XT-09 branch float',
                'preferredReceiptMethod' => 'bank_transfer',
            ])
            ->assertStatus(201);
        $requestId = (string) $reqRes->json('data.requestId');
        $this->assertEqualsWithDelta(0.0, $this->custodyBalance(), 0.001);

        // Reject then resubmit same request
        $this->actingAs($this->ownerA1, 'sanctum')
            ->postJson("/api/custody/requests/{$requestId}/reject", ['reason' => 'Clarify purpose'])
            ->assertOk();
        $this->assertEqualsWithDelta(0.0, $this->custodyBalance(), 0.001);

        $this->actingAs($this->bmA1, 'sanctum')
            ->postJson("/api/custody/requests/{$requestId}/resubmit")
            ->assertOk()
            ->assertJsonPath('data.requestId', $requestId);

        // Approve does not credit balance yet
        $this->actingAs($this->ownerA1, 'sanctum')
            ->postJson("/api/custody/requests/{$requestId}/approve")
            ->assertOk();
        $this->assertEqualsWithDelta(0.0, $this->custodyBalance(), 0.001);

        // Accountant executes transfer (still not credited until manager confirms receipt)
        $this->actingAs($this->accountant, 'sanctum')
            ->post('/api/custody/requests/' . $requestId . '/execute', [
                'transferReference' => 'TRX-XT09-500',
                'proof' => UploadedFile::fake()->create('proof.pdf', 20, 'application/pdf'),
            ], ['Accept' => 'application/json'])
            ->assertOk();
        $this->assertEqualsWithDelta(0.0, $this->custodyBalance(), 0.001);

        // Manager confirms receipt -> 500.00 credited once
        $this->actingAs($this->bmA1, 'sanctum')
            ->postJson("/api/custody/requests/{$requestId}/confirm-receipt")
            ->assertOk();
        $this->assertEqualsWithDelta(500.0, $this->custodyBalance(), 0.001);

        // 2. Delegated cashier within branch only
        $foreignCashier = Cashier::factory()->create([
            'branch_id' => $this->branchA2->id,
            'created_by' => $this->bmA2->id,
        ]);
        $this->actingAs($this->bmA1, 'sanctum')
            ->putJson('/api/branch-manager/expenses/delegations/cashiers/' . $foreignCashier->id)
            ->assertNotFound();

        $this->actingAs($this->bmA1, 'sanctum')
            ->putJson('/api/branch-manager/expenses/delegations/cashiers/' . $this->cashier->id)
            ->assertSuccessful()
            ->assertJsonPath('data.can_write_expenses', true);

        // 3. Prior authorization (pre-approval) does not deduct custody
        $preRes = $this->actingAs($this->cashier, 'sanctum')
            ->postJson('/api/branch-manager/expenses/pre-approval', [
                'purpose' => 'XT-09 pre-approval',
                'estimated_amount' => 500,
                'priority' => 'medium',
                'payment_method' => 'custody',
                'is_draft' => false,
            ])
            ->assertSuccessful();
        $preId = (string) $preRes->json('data.id');
        $this->actingAs($this->ownerA1, 'sanctum')
            ->postJson("/api/brand-owner/expenses/{$preId}/approve")
            ->assertOk();
        $this->assertEqualsWithDelta(500.0, $this->custodyBalance(), 0.001);

        // 4. Quick cash (30.00) + grouped invoice (45.00) = 75.00 -> custody 425.00 once
        $singleRes = $this->actingAs($this->cashier, 'sanctum')
            ->postJson('/api/branch-manager/expenses/quick-cash', [
                'expense_date' => now()->toDateString(),
                'expense_name' => 'XT-09 quick cash',
                'total_amount' => 30,
                'payment_method' => 'custody',
                'is_draft' => false,
                'items' => [['title' => 'Item 1', 'amount' => 30]],
            ])
            ->assertSuccessful();
        $singleId = (string) $singleRes->json('data.id');

        $groupedRes = $this->actingAs($this->cashier, 'sanctum')
            ->post('/api/branch-manager/expenses/grouped-invoice', [
                'payment_type' => 'full',
                'payment_method' => 'custody',
                'is_draft' => false,
                'invoices' => [[
                    'supplier_id' => $this->supplier->id,
                    'invoice_number' => 'INV-XT09-2',
                    'issue_date' => now()->toDateString(),
                    'is_tax_invoice' => false,
                    'items' => [[
                        'category_id' => $this->category->id,
                        'name' => 'Item 2',
                        'quantity' => 1,
                        'unit_price' => 45,
                    ]],
                    'invoice_receipts' => [UploadedFile::fake()->create('grouped.jpg', 10, 'image/jpeg')],
                ]],
            ], ['Accept' => 'application/json'])
            ->assertSuccessful();
        $groupedId = (string) $groupedRes->json('data.id');

        $this->assertEqualsWithDelta(425.0, $this->custodyBalance(), 0.001);

        // 5. Conflicting decisions: owner approves singleId, brand manager then tries to reject -> single terminal decision
        $this->actingAs($this->ownerA1, 'sanctum')
            ->postJson("/api/brand-owner/expenses/{$singleId}/approve")
            ->assertOk();
        $this->actingAs($this->managerA1, 'sanctum')
            ->postJson("/api/brand-owner/expenses/{$singleId}/reject", ['reason' => 'Conflicting late reject'])
            ->assertStatus(400);

        $this->assertSame('approved', Expense::withoutGlobalScopes()->findOrFail($singleId)->status);
        $this->assertEqualsWithDelta(425.0, $this->custodyBalance(), 0.001);

        // 6. Accountant cannot decide the grouped expense
        $groupedExpense = Expense::withoutGlobalScopes()->findOrFail($groupedId);
        $groupedOp = Operation::where('source_id', $groupedExpense->id)->first();
        if ($groupedOp !== null) {
            $this->actingAs($this->accountant, 'sanctum')
                ->postJson("/api/v1/company/me/operations/{$groupedOp->id}/approve")
                ->assertStatus(409)
                ->assertJsonPath('error.code', 'EXPENSE_DECISION_NOT_AUTHORIZED');
        }

        // Brand manager approves groupedId -> still 425.00 once, no drawer effect
        $this->actingAs($this->managerA1, 'sanctum')
            ->postJson("/api/brand-owner/expenses/{$groupedId}/approve")
            ->assertOk();
        $this->assertEqualsWithDelta(425.0, $this->custodyBalance(), 0.001);
        $this->assertSame(0, PersonalLedgerTransaction::count());
        $this->assertSame(0, DB::table('cashier_custody_transactions')->count());
    }
}
