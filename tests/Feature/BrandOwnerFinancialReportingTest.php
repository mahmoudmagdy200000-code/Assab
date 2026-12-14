<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Aggregator\Models\Aggregator;
use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\BrandOwner\Mail\FinancialReportMail;
use Modules\BrandOwner\Models\BrandOwner;
use Modules\BrandOwner\Models\BrandOwnerReportExport;
use Modules\Cashier\Models\Cashier;
use Modules\Expense\Models\Expense;
use Modules\Inventory\Models\ConsumptionDailyCoverage;
use Modules\Inventory\Models\ConsumptionDailyLine;
use Modules\Inventory\Models\InventoryMonthlyCost;
use Modules\Inventory\Models\InventoryStockMovement;
use Modules\Purchase\Models\BranchItem;
use Modules\Purchase\Models\GoodsReceipt;
use Modules\Purchase\Models\GoodsReceiptItem;
use Modules\Purchase\Models\Item;
use Modules\Purchase\Models\PurchaseInvoice;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Models\PurchaseOrderItem;
use Modules\Shift\Enums\ShiftStatus;
use Modules\Shift\Models\CashierShift;
use Modules\Shift\Models\Shift;
use Modules\Shift\Models\ShiftSalesBreakdown;
use Tests\TestCase;

/**
 * Covers the Brand Owner Financial Reporting API
 * (docs/tasks/brand-owner-financial-reporting-doc).
 *
 * Seeds real revenue (cashier_shifts + shift_sales_breakdown), costs (expenses)
 * and menu items (branch_item) so the computed figures — not just the shapes —
 * can be asserted against the documented P&L mapping.
 */
class BrandOwnerFinancialReportingTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private BranchManager $manager;

    private BrandOwner $owner;

    private Aggregator $aggregator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::factory()->create(['name' => 'Riyadh Branch']);
        $this->manager = BranchManager::factory()->create(['branch_id' => $this->branch->id]);
        $this->owner = BrandOwner::create([
            'name' => 'Owner One',
            'email' => 'owner@example.com',
            'phone' => '0500000000',
            'password' => 'secret-password',
            'is_active' => true,
            'is_first_login' => false,
            'status' => 'active',
        ]);

        $this->seedRevenue();
        $this->seedCosts();
        $this->seedMenu();
        $this->seedConfirmedMonthlyConsumption();
        $this->allowFinancialBranch($this->branch->id);
    }

    // ----------------------------------------------------------------
    // Seeders
    // ----------------------------------------------------------------

    /** Two completed shifts totalling 500,000 turnover, split across one channel. */
    private function seedRevenue(): void
    {
        $shift = Shift::factory()->create(['branch_id' => $this->branch->id]);
        $cashier = Cashier::factory()->create([
            'branch_id' => $this->branch->id,
            'created_by' => $this->manager->id,
        ]);

        $this->aggregator = Aggregator::factory()->create([
            'name' => 'Delivery A',
            'commission_rate' => 10,
        ]);

        foreach ([300000.0, 200000.0] as $i => $sales) {
            $cs = CashierShift::factory()->create([
                'cashier_id' => $cashier->id,
                'shift_id' => $shift->id,
                'shift_date' => now()->startOfMonth()->addDays($i)->toDateString(),
                'status' => ShiftStatus::COMPLETED,
                'total_sales' => $sales,
                'net_sales' => $sales * 0.85,
                'vat_amount' => $sales * 0.15,
            ]);

            ShiftSalesBreakdown::create([
                'cashier_shift_id' => $cs->id,
                'aggregator_id' => $this->aggregator->id,
                'amount' => $sales,
            ]);
        }
    }

    /** 200,000 direct cost (approved invoices) + 80,000 operating (quick cash). */
    private function seedCosts(): void
    {
        Expense::factory()->create([
            'branch_manager_id' => $this->manager->id,
            'expense_type' => 'single_invoice',
            'status' => 'approved',
            'total_amount' => 200000,
            'vat_amount' => 30000,
        ]);

        Expense::factory()->create([
            'branch_manager_id' => $this->manager->id,
            'expense_type' => 'quick_cash',
            'status' => 'approved',
            'total_amount' => 80000,
        ]);
    }

    /** Four menu items with varied price/quantity to populate all quadrants. */
    private function seedMenu(): void
    {
        $specs = [
            ['Grilled Chicken', 'Grills', 60, 400],
            ['Beef Burger', 'Burgers', 45, 300],
            ['Garden Salad', 'Salads', 25, 80],
            ['Cola', 'Beverages', 10, 500],
        ];

        foreach ($specs as [$name, $category, $price, $qty]) {
            $item = Item::create(['name' => $name, 'category' => $category, 'is_active' => true]);
            BranchItem::create([
                'branch_id' => $this->branch->id,
                'item_id' => $item->id,
                'price' => $price,
                'quantity' => $qty,
            ]);
        }
    }

    /** Import complete daily coverage and an approved cost for 100,000 SAR COGS. */
    private function seedConfirmedMonthlyConsumption(): void
    {
        $companyId = (string) Str::uuid();
        $this->branch->update(['asab_company_id' => $companyId]);
        $item = Item::query()->where('name', 'Beef Burger')->firstOrFail();
        $period = now()->startOfMonth();
        $days = $period->daysInMonth;

        InventoryMonthlyCost::create([
            'company_id' => $companyId,
            'branch_id' => $this->branch->id,
            'item_id' => $item->id,
            'year_month' => $period->format('Y-m'),
            'unit_cost_halalas' => 10000,
            'status' => InventoryMonthlyCost::STATUS_APPROVED,
        ]);

        for ($day = 1; $day <= $days; $day++) {
            $businessDate = $period->copy()->day($day)->toDateString();
            $coverage = ConsumptionDailyCoverage::create([
                'company_id' => $companyId,
                'source_system' => 'external_pos',
                'branch_id' => $this->branch->id,
                'branch_code' => 'FINANCIAL-TEST',
                'business_date' => $businessDate,
                'revision' => 1,
                'day_status' => 'COMPLETE',
                'includes_waste' => false,
                'source_ref' => 'financial-test-'.$day,
                'content_hash' => hash('sha256', $businessDate.$item->id),
                'status' => 'CONFIRMED',
                'batch_id' => (string) Str::uuid(),
                'confirmed_by_id' => $this->owner->id,
                'confirmed_at' => now(),
            ]);

            if ($day === 1) {
                ConsumptionDailyLine::create([
                    'coverage_id' => $coverage->id,
                    'company_id' => $companyId,
                    'branch_id' => $this->branch->id,
                    'business_date' => $businessDate,
                    'item_id' => $item->id,
                    'item_code' => 'BEEF-BURGER',
                    'unit_code' => 'EA',
                    'consumed_qty' => 1000,
                    'included_waste_qty' => 0,
                    'normal_consumed_qty' => 1000,
                ]);
            }
        }
    }

    private function actingAsOwner()
    {
        return $this->actingAs($this->owner, 'sanctum');
    }

    private function allowFinancialBranch(string $branchId): void
    {
        $scope = \Mockery::mock(\Modules\Admin\Services\MobileBranchScopeService::class)->makePartial();
        $scope->shouldReceive('visibleBranchIds')->andReturn([$branchId]);
        // This fixture mocks the authorized scope, not the identity mapping.
        // G15 requires both authorized branches and brands. Real tenant checks
        // remain covered by the identity-linked ExpenseExportSecurityTest.
        $scope->shouldReceive('visibleBrandIds')->andReturn([(string) Str::uuid()]);
        app()->instance(\Modules\Admin\Services\MobileBranchScopeService::class, $scope);
    }

    // ----------------------------------------------------------------
    // 1. Profit & Loss
    // ----------------------------------------------------------------

    public function test_profit_and_loss_shape_and_values(): void
    {
        $res = $this->actingAsOwner()->getJson(
            '/api/brand-owner/financial/profit-and-loss?branch_id='.$this->branch->id
        );

        $res->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'data' => [
                    'year', 'month', 'branch_id', 'branch_name',
                    'summary' => ['total_revenue', 'total_expenses', 'net_profit', 'profit_margin_percentage', 'is_profit', 'cogs_status', 'cogs_unavailable_reason'],
                    'chart' => ['turnover_total', 'direct_cost_total', 'gross_profit', 'grand_total_cost', 'profitability_amount', 'g_and_a_expenses', 'other_income_expenses', 'net_profit_and_loss', 'cogs_status', 'cogs_unavailable_reason'],
                ],
            ]);

        $this->assertEquals($this->branch->id, $res->json('data.branch_id'));
        $this->assertEquals($this->branch->name, $res->json('data.branch_name'));

        // Turnover 500k; imported COGS 100k; operating 80k => gross 400k, net 320k.
        $this->assertEquals(500000.0, $res->json('data.summary.total_revenue'));
        $this->assertEquals(180000.0, $res->json('data.summary.total_expenses'));
        $this->assertEquals(320000.0, $res->json('data.summary.net_profit'));
        $this->assertEquals(64.0, $res->json('data.summary.profit_margin_percentage'));
        $this->assertSame('available', $res->json('data.summary.cogs_status'));
        $this->assertTrue($res->json('data.summary.is_profit'));
        $this->assertEquals(400000.0, $res->json('data.chart.gross_profit'));
        $this->assertEquals(100000.0, $res->json('data.chart.direct_cost_total'));
        $this->assertEquals(80000.0, $res->json('data.chart.g_and_a_expenses'));
        $this->assertEquals(0.0, $res->json('data.chart.other_income_expenses'));
        // profitability_amount = turnover − grand_total_cost = net profit.
        $this->assertEquals(320000.0, $res->json('data.chart.profitability_amount'));
        $this->assertEquals(320000.0, $res->json('data.chart.net_profit_and_loss'));
    }

    public function test_profit_and_loss_does_not_use_purchase_invoices_without_confirmed_consumption(): void
    {
        ConsumptionDailyLine::query()->where('branch_id', $this->branch->id)->delete();
        ConsumptionDailyCoverage::query()->where('branch_id', $this->branch->id)->delete();

        $response = $this->actingAsOwner()->getJson(
            '/api/brand-owner/financial/profit-and-loss?branch_id='.$this->branch->id
        )->assertStatus(200);

        $response->assertJsonPath('data.summary.cogs_status', 'unavailable')
            ->assertJsonPath('data.summary.net_profit', null)
            ->assertJsonPath('data.chart.direct_cost_total', null)
            ->assertJsonPath('data.chart.gross_profit', null);
    }

    public function test_brand_owner_cogs_delegates_only_authorized_company_branch_pairs(): void
    {
        $companyId = (string) \Illuminate\Support\Str::uuid();
        $this->branch->update(['asab_company_id' => $companyId]);
        $otherBranch = Branch::factory()->create([
            'name' => 'Other Brand Branch',
            'asab_company_id' => (string) \Illuminate\Support\Str::uuid(),
        ]);
        $this->allowFinancialBranch($this->branch->id);

        $scopePair = [[
            'companyId' => $companyId,
            'branchId' => (string) $this->branch->id,
        ]];
        $costService = \Mockery::mock(\Modules\Inventory\Services\ConsumptionCostService::class);
        $costService->shouldReceive('calculate')
            ->twice()
            ->with($scopePair, now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString())
            ->andReturn(['amount' => 30000, 'status' => 'available', 'reason' => null]);
        app()->instance(\Modules\Inventory\Services\ConsumptionCostService::class, $costService);

        $start = now()->startOfMonth();
        $end = now()->endOfMonth();
        $this->actingAsOwner();
        $cogs = app(\Modules\BrandOwner\Services\Financial\FinancialDataService::class)
            ->consumptionCostOfGoodsSold(null, $start, $end);
        $this->assertEquals(300.0, $cogs['amount']);
        $this->assertSame('available', $cogs['status']);
        $this->assertNotSame($this->branch->id, $otherBranch->id);

        $this->actingAsOwner()->getJson(
            '/api/brand-owner/financial/profit-and-loss?branch_id='.$this->branch->id
        )->assertStatus(200)
            ->assertJsonPath('data.summary.cogs_status', 'available')
            ->assertJsonPath('data.chart.direct_cost_total', 300);
    }

    public function test_profit_and_loss_defaults_to_first_branch_when_branch_id_omitted(): void
    {
        $res = $this->actingAsOwner()->getJson('/api/brand-owner/financial/profit-and-loss');

        $res->assertStatus(200)->assertJsonPath('success', true);
        // Omitting branch_id must resolve to a real branch (the first), not null/all.
        $this->assertEquals($this->branch->id, $res->json('data.branch_id'));
        $this->assertEquals('Riyadh Branch', $res->json('data.branch_name'));
        $this->assertEquals(500000.0, $res->json('data.summary.total_revenue'));
    }

    public function test_profit_and_loss_export_returns_file_url(): void
    {
        Storage::fake('public');
        Storage::fake('local');

        $res = $this->actingAsOwner()->postJson('/api/brand-owner/financial/profit-and-loss/export', [
            'year' => (int) now()->year,
            'month' => (int) now()->month,
            'branch_id' => $this->branch->id,
            'format_type' => 'PDF',
        ]);

        $res->assertStatus(200)
            ->assertJsonStructure(['data' => ['file_url']]);
        $this->assertNotEmpty($res->json('data.file_url'));
    }

    public function test_profit_and_loss_export_accepts_lowercase_format_type(): void
    {
        Storage::fake('public');
        Storage::fake('local');

        $res = $this->actingAsOwner()->postJson('/api/brand-owner/financial/profit-and-loss/export', [
            'year' => (int) now()->year,
            'month' => (int) now()->month,
            'branch_id' => $this->branch->id,
            'format_type' => 'pdf',
        ]);

        $res->assertStatus(200)
            ->assertJsonStructure(['data' => ['file_url']]);
        $this->assertNotEmpty($res->json('data.file_url'));
    }

    public function test_profit_and_loss_email_dispatches_mail(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        Mail::fake();

        $res = $this->actingAsOwner()->postJson('/api/brand-owner/financial/profit-and-loss/email', [
            'year' => (int) now()->year,
            'month' => (int) now()->month,
            'branch_id' => $this->branch->id,
            'email' => 'boss@example.com',
        ]);

        $res->assertStatus(200)->assertJsonPath('success', true);
        Mail::assertSent(FinancialReportMail::class);
    }

    // ----------------------------------------------------------------
    // 2/3. Sales channel
    // ----------------------------------------------------------------

    public function test_sales_channel_analysis_shape(): void
    {
        $res = $this->actingAsOwner()->getJson(
            '/api/brand-owner/financial/sales-channel-analysis?branch_id='.$this->branch->id
        );

        $res->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'year', 'month', 'compared_year', 'compared_month', 'month_name', 'branch_id', 'branch_name',
                    'summary' => ['total_sales', 'total_profitability', 'total_profitability_percentage', 'net_profit_percentage', 'profit_margin_percentage'],
                    'chart_data' => ['main_month', 'main_year', 'main_value', 'compared_month', 'compared_year', 'compared_value'],
                ],
            ]);

        // One channel carrying the full 500k of sales.
        $this->assertEquals(500000.0, $res->json('data.summary.total_sales'));
        $this->assertEquals(500000.0, $res->json('data.chart_data.main_value'));
    }

    public function test_sales_channel_analysis_defaults_to_first_branch_when_branch_id_omitted(): void
    {
        $res = $this->actingAsOwner()->getJson('/api/brand-owner/financial/sales-channel-analysis');

        $res->assertStatus(200)->assertJsonPath('success', true);
        // branch_id is now optional and defaults to the first branch from the DB.
        $this->assertEquals($this->branch->id, $res->json('data.branch_id'));
        $this->assertEquals('Riyadh Branch', $res->json('data.branch_name'));
        $this->assertEquals(500000.0, $res->json('data.summary.total_sales'));
    }

    public function test_sales_channel_level2_shape(): void
    {
        $res = $this->actingAsOwner()->getJson(
            '/api/brand-owner/financial/sales-channel-level2?branch_id='.$this->branch->id
        );

        $res->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'year', 'month', 'compared_year', 'compared_month', 'month_name', 'total_count',
                    'items' => [['id', 'name', 'image', 'sales_amount', 'percentage_change', 'is_positive', 'comparison_text', 'commission_amount', 'commission_percentage', 'profitability_amount', 'profitability_percentage', 'order_count', 'average_order_value']],
                    'chart_data' => [['month', 'value']],
                ],
            ]);

        $this->assertEquals(1, $res->json('data.total_count'));
        // 10% commission on 500k = 50k; profitability = 450k.
        $this->assertEquals(50000.0, $res->json('data.items.0.commission_amount'));
        $this->assertEquals(450000.0, $res->json('data.items.0.profitability_amount'));
    }

    // ----------------------------------------------------------------
    // 4. Smart comparison
    // ----------------------------------------------------------------

    public function test_smart_comparison_month_type(): void
    {
        $res = $this->actingAsOwner()->getJson(
            '/api/brand-owner/financial/smart-comparison?type=month&branch_id='.$this->branch->id
        );

        $res->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'year', 'month', 'compared_year', 'compared_month', 'month_name', 'compared_month_name', 'type',
                    'branch_id', 'branch_name', 'compared_branch_id', 'compared_branch_name',
                    'summary' => ['total_sales', 'total_profitability', 'total_profitability_percentage', 'net_profit_percentage', 'profit_margin_percentage'],
                    'chart_data' => ['main_month', 'main_year', 'main_value', 'compared_month', 'compared_year', 'compared_value'],
                ],
            ])
            ->assertJsonPath('data.type', 'month');
        $this->assertEquals(500000.0, $res->json('data.chart_data.main_value'));
    }

    public function test_smart_comparison_defaults_to_first_branch_when_branch_id_omitted(): void
    {
        $res = $this->actingAsOwner()->getJson('/api/brand-owner/financial/smart-comparison?type=month');

        $res->assertStatus(200)->assertJsonPath('success', true);
        // Omitting branch_id must resolve to a real branch (the first), not fail validation.
        $this->assertEquals($this->branch->id, $res->json('data.branch_id'));
        $this->assertEquals('Riyadh Branch', $res->json('data.branch_name'));
        $this->assertEquals(500000.0, $res->json('data.chart_data.main_value'));
    }

    public function test_smart_comparison_branch_type_defaults_compared_branch(): void
    {
        $other = Branch::factory()->create(['name' => 'Zulfi Branch']);

        $res = $this->actingAsOwner()->getJson('/api/brand-owner/financial/smart-comparison?type=branch');

        $res->assertStatus(200)->assertJsonPath('success', true);
        // Main branch = first alphabetically; compared branch = next one, never "all branches".
        $this->assertEquals($this->branch->id, $res->json('data.branch_id'));
        $this->assertEquals($other->id, $res->json('data.compared_branch_id'));
        $this->assertEquals('Zulfi Branch', $res->json('data.compared_branch_name'));
        $this->assertEquals(0.0, $res->json('data.chart_data.compared_value'));
    }

    public function test_smart_comparison_export_and_email_without_branch_id(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        Mail::fake();

        $export = $this->actingAsOwner()->postJson('/api/brand-owner/financial/smart-comparison/export', [
            'type' => 'month',
            'format_type' => 'pdf',
        ]);
        $export->assertStatus(200)->assertJsonStructure(['data' => ['file_url']]);
        $this->assertNotEmpty($export->json('data.file_url'));

        $this->actingAsOwner()->postJson('/api/brand-owner/financial/smart-comparison/email', [
            'type' => 'month',
            'email' => 'boss@example.com',
        ])->assertStatus(200)->assertJsonPath('success', true);

        Mail::assertSent(FinancialReportMail::class);
    }

    // ----------------------------------------------------------------
    // 5. Profit vs cash
    // ----------------------------------------------------------------

    public function test_profit_vs_cash_reconciliation_shape(): void
    {
        $this->actingAsOwner()->getJson('/api/brand-owner/financial/profit-vs-cash-reconciliation')
            ->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'date_range_label', 'monthly_profits', 'current_cash', 'difference',
                    'pending_sales' => ['total', 'paid_amount', 'shown_in_profits', 'reason', 'items'],
                    'rent_paid' => ['amount', 'paid_amount', 'shown_in_profits'],
                    'previous_expense_reconciliation' => ['amount'],
                    'advances_fixed_assets' => ['amount'],
                    'zakat_taxes' => ['amount', 'bought_amount', 'used_amount'],
                    'unused_inventory' => ['total', 'reason', 'items'],
                    'non_cash_expenses' => ['depreciation', 'others', 'total', 'reason'],
                    'supplier_obligations' => ['total', 'reason', 'items'],
                    'accrued_salaries' => ['total', 'reason', 'items'],
                    'expected_cash', 'final_result_info',
                ],
            ]);
    }

    // ----------------------------------------------------------------
    // 6. Break-even
    // ----------------------------------------------------------------

    public function test_break_even_analysis_shape_and_status(): void
    {
        $res = $this->actingAsOwner()->getJson(
            '/api/brand-owner/financial/break-even-analysis?branch_id='.$this->branch->id
        );

        $res->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'year', 'month', 'month_name', 'previous_month_name', 'branch_id', 'branch_name',
                    'status', 'current_point_position',
                    'metrics' => ['current_point_x', 'current_point_y', 'fixed_cost_x', 'fixed_cost_y'],
                    'fixed_costs' => ['rent_and_utilities', 'salaries', 'insurance_and_licenses', 'total_fixed'],
                    'contribution_margin' => ['gross_profit_margin', 'variable_costs'],
                    'formula' => ['fixed_costs', 'contribution_margin', 'result'],
                ],
            ]);

        $this->assertContains($res->json('data.status'), ['very_safe', 'safe', 'at_break_even', 'risk', 'high_risk']);
        // Variable costs come from imported consumption, not the 200k invoice spend.
        $this->assertEquals(100000.0, $res->json('data.contribution_margin.variable_costs'));
        $this->assertTrue($res->json('data.fixed_costs.is_estimated'));
        $this->assertSame('quick_cash_expenses_apportioned_40_50_10', $res->json('data.fixed_costs.source'));
        $this->assertEquals(32000.0, $res->json('data.fixed_costs.rent_and_utilities'));
        $this->assertEquals(40000.0, $res->json('data.fixed_costs.salaries'));
        $this->assertEquals(8000.0, $res->json('data.fixed_costs.insurance_and_licenses'));
    }

    public function test_break_even_analysis_defaults_to_first_branch_when_branch_id_omitted(): void
    {
        $res = $this->actingAsOwner()->getJson('/api/brand-owner/financial/break-even-analysis');

        $res->assertStatus(200)->assertJsonPath('success', true);
        $this->assertEquals($this->branch->id, $res->json('data.branch_id'));
        $this->assertEquals('Riyadh Branch', $res->json('data.branch_name'));
        $this->assertEquals(100000.0, $res->json('data.contribution_margin.variable_costs'));
    }

    // ----------------------------------------------------------------
    // 7. Operational profitability
    // ----------------------------------------------------------------

    public function test_operational_profitability_shape(): void
    {
        $this->actingAsOwner()->getJson('/api/brand-owner/financial/operational-profitability')
            ->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'metrics' => ['overall_performance', 'overall_score', 'stars_count'],
                    'core_indicators' => ['operating_profit', 'operating_profit_change', 'operating_profit_is_positive', 'ebitda', 'ebitda_change', 'ebitda_is_positive', 'gross_profit_margin', 'gross_profit_margin_change', 'gross_profit_margin_is_positive', 'return_on_sales', 'return_on_sales_label'],
                    'efficiency' => ['productivity_per_employee', 'productivity_per_employee_change', 'productivity_is_positive', 'labor_cost', 'labor_cost_label', 'inventory_turnover', 'inventory_turnover_unit', 'average_transaction_value', 'space_efficiency', 'space_efficiency_unit'],
                    'benchmark' => ['profit_margin_your_restaurant', 'profit_margin_industry', 'labor_cost_your_restaurant', 'labor_cost_industry', 'inventory_turnover_your_restaurant', 'inventory_turnover_industry'],
                ],
            ]);
    }

    public function test_operational_profitability_email_accepts_blank_or_omitted_format_type(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        Mail::fake();

        // Blank format_type must fall back to PDF instead of failing the `in` rule.
        $this->actingAsOwner()->postJson('/api/brand-owner/financial/operational-profitability/email', [
            'email' => 'boss@example.com',
            'format_type' => '',
        ])->assertStatus(200)->assertJsonPath('success', true);

        $this->actingAsOwner()->postJson('/api/brand-owner/financial/operational-profitability/email', [
            'email' => 'boss@example.com',
        ])->assertStatus(200)->assertJsonPath('success', true);

        $this->actingAsOwner()->postJson('/api/brand-owner/financial/operational-profitability/email', [
            'email' => 'boss@example.com',
            'format_type' => 'excel',
        ])->assertStatus(200)->assertJsonPath('success', true);

        Mail::assertSent(FinancialReportMail::class, 3);
    }

    // ----------------------------------------------------------------
    // 8. Menu engineering
    // ----------------------------------------------------------------

    public function test_menu_engineering_shape(): void
    {
        $res = $this->actingAsOwner()->getJson(
            '/api/brand-owner/financial/menu-engineering?branch_id='.$this->branch->id
        );

        $res->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'year', 'month', 'month_name', 'compared_year', 'compared_month', 'compared_month_name', 'branch_id', 'branch_name',
                    'puzzles' => ['items_count', 'percentage', 'is_high_profitability'],
                    'stars' => ['items_count', 'percentage', 'is_high_profitability'],
                    'dogs' => ['items_count', 'percentage', 'is_high_profitability'],
                    'workhorses' => ['items_count', 'percentage', 'is_high_profitability'],
                    'puzzles_category' => ['items_count', 'percentage', 'amount', 'amount_percentage', 'items'],
                    'stars_category' => ['items_count', 'percentage', 'amount', 'amount_percentage', 'items'],
                    'dogs_category' => ['items_count', 'percentage', 'amount', 'amount_percentage', 'items'],
                    'workhorses_category' => ['items_count', 'percentage', 'amount', 'amount_percentage', 'items'],
                ],
            ]);

        $total = $res->json('data.stars.items_count')
            + $res->json('data.puzzles.items_count')
            + $res->json('data.dogs.items_count')
            + $res->json('data.workhorses.items_count');
        $this->assertEquals(4, $total);
        $this->assertTrue($res->json('data.costs_include_estimates'));
        $this->assertEquals(4, $res->json('data.estimated_cost_items_count'));
        $this->assertSame('branch_item_quantity_proxy', $res->json('data.popularity_basis'));
        $this->assertSame('estimated_unit_margin_proxy', $res->json('data.profitability_basis'));
        $this->assertTrue($res->json('data.stars.is_high_profitability'));
        $this->assertFalse($res->json('data.dogs.is_high_profitability'));
    }

    public function test_menu_engineering_defaults_to_first_branch_when_branch_id_omitted(): void
    {
        $res = $this->actingAsOwner()->getJson('/api/brand-owner/financial/menu-engineering');

        $res->assertStatus(200)->assertJsonPath('success', true);
        $this->assertEquals($this->branch->id, $res->json('data.branch_id'));
        $this->assertEquals('Riyadh Branch', $res->json('data.branch_name'));
        $total = $res->json('data.stars.items_count')
            + $res->json('data.puzzles.items_count')
            + $res->json('data.dogs.items_count')
            + $res->json('data.workhorses.items_count');
        $this->assertEquals(4, $total);
    }

    public function test_menu_engineering_rejects_branch_outside_owner_scope(): void
    {
        $otherBranch = Branch::factory()->create(['name' => 'Other Brand Branch']);

        $this->actingAsOwner()->getJson('/api/brand-owner/financial/menu-engineering?branch_id='.$otherBranch->id)
            ->assertForbidden();
    }

    public function test_menu_engineering_export_and_email_without_period_or_branch(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        Mail::fake();

        // Only format_type is required — period + branch default like the GET index.
        $export = $this->actingAsOwner()->postJson('/api/brand-owner/financial/menu-engineering/export', [
            'format_type' => 'excel',
        ]);
        $export->assertStatus(200)->assertJsonStructure(['data' => ['file_url']]);
        $this->assertNotEmpty($export->json('data.file_url'));

        $this->actingAsOwner()->postJson('/api/brand-owner/financial/menu-engineering/email', [
            'email' => 'boss@example.com',
        ])->assertStatus(200)->assertJsonPath('success', true);

        Mail::assertSent(FinancialReportMail::class);
    }

    // ----------------------------------------------------------------
    // 9. Item test
    // ----------------------------------------------------------------

    public function test_item_test_submit_and_saved(): void
    {
        $res = $this->actingAsOwner()->postJson('/api/brand-owner/financial/item-test/submit', [
            'branch_id' => $this->branch->id,
            'item_name' => 'New Chicken Burger',
            'expected_selling_price' => 45.0,
            'production_cost' => 25.0,
            'expected_sales' => 500,
            'expected_growth' => 10.0,
        ]);

        $res->assertStatus(201)
            ->assertJsonStructure([
                'data' => ['id', 'profit_margin', 'profit_margin_label', 'expected_monthly_profit', 'expected_classification', 'menu_impact', 'date', 'branch_name', 'item_name', 'expected_selling_price', 'production_cost', 'expected_sales', 'expected_growth'],
            ]);

        // (45-25)/45 = 44.44%; monthly profit = 20 * 500 = 10000.
        $this->assertEquals(44.44, $res->json('data.profit_margin'));
        $this->assertEquals(10000.0, $res->json('data.expected_monthly_profit'));

        $this->actingAsOwner()->getJson('/api/brand-owner/financial/item-test/saved-tests')
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data');
    }

    public function test_item_test_submit_defaults_to_first_branch_when_branch_id_omitted(): void
    {
        $res = $this->actingAsOwner()->postJson('/api/brand-owner/financial/item-test/submit', [
            'item_name' => 'No-Branch Item',
            'expected_selling_price' => 45.0,
            'production_cost' => 25.0,
            'expected_sales' => 500,
            'expected_growth' => 10.0,
        ]);

        // branch_id omitted → resolved to the first branch and stored on the test.
        $res->assertStatus(201)->assertJsonPath('success', true);
        $this->assertEquals('Riyadh Branch', $res->json('data.branch_name'));
        $this->assertEquals(44.44, $res->json('data.profit_margin'));
    }

    // ----------------------------------------------------------------
    // 10. Price simulator
    // ----------------------------------------------------------------

    public function test_price_simulator_flow(): void
    {
        $this->allowFinancialBranch($this->branch->id);
        $item = Item::query()->where('name', 'Beef Burger')->first();

        $this->actingAsOwner()->getJson('/api/brand-owner/financial/price-simulator/items')
            ->assertStatus(200)
            ->assertJsonStructure(['data' => [['id', 'name']]]);

        $info = $this->actingAsOwner()->getJson(
            '/api/brand-owner/financial/price-simulator/item-info?branch_id='.$this->branch->id.'&item_id='.$item->id
        );
        $info->assertStatus(200)
            ->assertJsonStructure(['data' => ['item_id', 'item_name', 'current_selling_price', 'production_cost', 'current_monthly_sales', 'current_monthly_sales_basis', 'expected_growth_percentage']])
            ->assertJsonPath('data.current_monthly_sales_basis', 'branch_item_quantity_proxy');
        $this->assertEquals(45.0, $info->json('data.current_selling_price'));

        $sim = $this->actingAsOwner()->postJson('/api/brand-owner/financial/price-simulator/simulate', [
            'branch_id' => $this->branch->id,
            'item_id' => $item->id,
            'change_price' => 50.0,
            'expected_growth_decline' => -10.0,
        ]);
        $sim->assertStatus(201)
            ->assertJsonStructure([
                'data' => ['new_price', 'expected_sales', 'expected_sales_change_percentage', 'new_unit_profit', 'new_unit_profit_change_percentage', 'new_monthly_profit', 'profit_change', 'profit_change_percentage', 'date', 'branch_name', 'item_name', 'current_selling_price', 'production_cost', 'current_monthly_sales', 'current_monthly_sales_basis', 'expected_growth_percentage'],
            ])
            ->assertJsonPath('data.current_monthly_sales_basis', 'branch_item_quantity_proxy');
        $this->assertEquals(50.0, $sim->json('data.new_price'));

        $saved = $this->actingAsOwner()->getJson('/api/brand-owner/financial/price-simulator/saved-scenarios')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonStructure([
                'data' => [[
                    'id',
                    'details' => ['new_price', 'expected_sales', 'new_unit_profit', 'new_monthly_profit', 'profit_change', 'date', 'branch_name', 'item_name', 'current_selling_price', 'production_cost', 'current_monthly_sales', 'current_monthly_sales_basis', 'expected_growth_percentage'],
                ]],
            ]);
        // The scenario id is exposed so the frontend can export/email a saved scenario.
        $this->assertNotEmpty($saved->json('data.0.id'));
        $this->assertEquals(50.0, $saved->json('data.0.details.new_price'));
        $this->assertSame('not_recorded_for_saved_scenario', $saved->json('data.0.details.current_monthly_sales_basis'));
    }

    public function test_item_info_uses_real_latest_purchase_cost(): void
    {
        $this->allowFinancialBranch($this->branch->id);
        // Beef Burger sells at 45; ratio fallback would be 18.0 (45 * 0.40).
        $item = Item::query()->where('name', 'Beef Burger')->first();

        $po = PurchaseOrder::factory()->create(['branch_id' => $this->branch->id]);
        $po->update(['status' => \Modules\Purchase\Enums\OrderStatus::CLOSED]);
        // Older purchase at 20, newer at 12 — the latest (12) must win.
        PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $po->id,
            'item_id' => $item->id,
            'unit_price' => 20.0,
            'quantity_received' => 1,
            'created_at' => now()->subDays(10),
        ]);
        PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $po->id,
            'item_id' => $item->id,
            'unit_price' => 12.0,
            'quantity_received' => 1,
            'created_at' => now()->subDay(),
        ]);

        $info = $this->actingAsOwner()->getJson(
            '/api/brand-owner/financial/price-simulator/item-info?branch_id='.$this->branch->id.'&item_id='.$item->id
        );

        $info->assertStatus(200);
        // Real cost (latest purchase 12.0), not the 18.0 ratio estimate.
        $this->assertEquals(12.0, $info->json('data.production_cost'));
    }

    public function test_actual_item_cost_above_selling_price_is_preserved_as_a_loss(): void
    {
        $this->allowFinancialBranch($this->branch->id);
        $item = Item::query()->where('name', 'Beef Burger')->firstOrFail();
        $po = PurchaseOrder::factory()->create([
            'branch_id' => $this->branch->id,
            'status' => \Modules\Purchase\Enums\OrderStatus::CLOSED,
        ]);
        PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $po->id,
            'item_id' => $item->id,
            'unit_price' => 60.0,
            'quantity_received' => 1,
        ]);

        $this->actingAsOwner()->getJson(
            '/api/brand-owner/financial/price-simulator/item-info?branch_id='.$this->branch->id.'&item_id='.$item->id
        )->assertStatus(200)
            ->assertJsonPath('data.production_cost', 60)
            ->assertJsonPath('data.production_cost_is_estimated', false)
            ->assertJsonPath('data.production_cost_source', 'latest_purchase_order_item')
            ->assertJsonPath('data.current_monthly_sales_basis', 'branch_item_quantity_proxy');
    }

    public function test_bi_reports_use_approved_invoice_cost_over_original_po_price_and_preserve_loss(): void
    {
        $this->allowFinancialBranch($this->branch->id);
        $item = Item::query()->where('name', 'Beef Burger')->firstOrFail();

        BranchItem::query()
            ->where('branch_id', $this->branch->id)
            ->where('item_id', $item->id)
            ->update(['price' => 46.00, 'quantity' => 10]);

        $po = PurchaseOrder::factory()->create([
            'branch_id' => $this->branch->id,
            'status' => \Modules\Purchase\Enums\OrderStatus::CLOSED,
        ]);
        $poItem = PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $po->id,
            'item_id' => $item->id,
            'unit_price' => 45.00,
            'quantity_ordered' => 1,
            'quantity_confirmed' => 1,
            'quantity_received' => 1,
        ]);

        $receipt = GoodsReceipt::create([
            'receipt_number' => 'GR-BI-4725',
            'purchase_order_id' => $po->id,
            'branch_id' => $this->branch->id,
            'received_by' => $this->manager->id,
            'status' => 'completed',
            'cost_adjustment_status' => 'adjusted',
        ]);
        $receiptItem = GoodsReceiptItem::create([
            'goods_receipt_id' => $receipt->id,
            'purchase_order_item_id' => $poItem->id,
            'item_id' => $item->id,
            'item_name' => $item->name,
            'unit_of_measurement' => 'unit',
            'quantity_ordered' => 1,
            'quantity_received' => 1,
            'quantity_available_posted' => 1,
            'unit_price' => 45.00,
            'expected_total' => 45.00,
            'received_total' => 45.00,
        ]);
        $invoice = PurchaseInvoice::create([
            'invoice_number' => 'INV-BI-4725',
            'goods_receipt_id' => $receipt->id,
            'purchase_order_id' => $po->id,
            'supplier_id' => $po->supplier_id,
            'invoice_date' => today()->toDateString(),
            'amount_before_tax' => 47.25,
            'tax_rate' => 15.00,
            'tax_amount' => 7.09,
            'total_amount' => 54.34,
            'final_amount' => 54.34,
            'status' => 'pending',
        ]);

        InventoryStockMovement::create([
            'idempotency_key' => 'bi-test-purchase-in-'.$receiptItem->id,
            'company_id' => (string) $this->branch->asab_company_id,
            'branch_id' => $this->branch->id,
            'item_id' => $item->id,
            'movement_type' => 'purchase_in',
            'qty_delta' => 1.000,
            'unit_cost_halalas' => 4500,
            'total_cost_halalas' => 4500,
            'source_type' => 'goods_receipt',
            'source_id' => $receipt->id,
            'revision' => 1,
            'cost_source' => 'PO_UNIT_PRICE_PROVISIONAL',
            'posted_at' => now(),
            'created_by_id' => $this->manager->id,
            'meta' => ['goods_receipt_item_id' => $receiptItem->id, 'purchase_order_item_id' => $poItem->id],
        ]);
        InventoryStockMovement::create([
            'idempotency_key' => 'bi-test-invoice-adj-'.$receiptItem->id,
            'company_id' => (string) $this->branch->asab_company_id,
            'branch_id' => $this->branch->id,
            'item_id' => $item->id,
            'movement_type' => 'purchase_cost_adjustment',
            'qty_delta' => 0.000,
            'unit_cost_halalas' => 0,
            'total_cost_halalas' => 225,
            'source_type' => 'goods_receipt',
            'source_id' => $receipt->id,
            'revision' => 2,
            'cost_source' => 'INVOICE_VALUE_ADJUSTMENT',
            'posted_at' => now(),
            'created_by_id' => $this->manager->id,
            'meta' => [
                'goods_receipt_item_id' => $receiptItem->id,
                'purchase_invoice_id' => $invoice->id,
                'approved_item_target_halalas' => 4725,
            ],
        ]);

        $this->actingAsOwner()->getJson(
            '/api/brand-owner/financial/price-simulator/item-info?branch_id='.$this->branch->id.'&item_id='.$item->id
        )->assertStatus(200)
            ->assertJsonPath('data.current_selling_price', 46)
            ->assertJsonPath('data.production_cost', 47.25)
            ->assertJsonPath('data.production_cost_is_estimated', false)
            ->assertJsonPath('data.production_cost_source', 'latest_approved_invoice_cost');

        $this->actingAsOwner()->postJson('/api/brand-owner/financial/price-simulator/simulate', [
            'branch_id' => $this->branch->id,
            'item_id' => $item->id,
            'change_price' => 46.00,
            'expected_growth_decline' => 0.0,
        ])->assertStatus(201)
            ->assertJsonPath('data.production_cost', 47.25)
            ->assertJsonPath('data.production_cost_source', 'latest_approved_invoice_cost')
            ->assertJsonPath('data.new_unit_profit', -1.25)
            ->assertJsonPath('data.new_monthly_profit', -12.5);

        $this->actingAsOwner()->getJson('/api/brand-owner/financial/menu-engineering?branch_id='.$this->branch->id)
            ->assertStatus(200)
            ->assertJsonPath('data.approved_invoice_cost_items_count', 1)
            ->assertJsonPath('data.po_proxy_cost_items_count', 0)
            ->assertJsonPath('data.estimated_cost_items_count', 3);
    }

    public function test_menu_engineering_export_labels_po_proxy_separately_from_approved_invoice_cost(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $this->allowFinancialBranch($this->branch->id);
        $item = Item::query()->where('name', 'Beef Burger')->firstOrFail();

        $po = PurchaseOrder::factory()->create([
            'branch_id' => $this->branch->id,
            'status' => \Modules\Purchase\Enums\OrderStatus::CLOSED,
        ]);
        PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $po->id,
            'item_id' => $item->id,
            'unit_price' => 45.00,
            'quantity_received' => 1,
        ]);

        $this->actingAsOwner()->getJson('/api/brand-owner/financial/menu-engineering?branch_id='.$this->branch->id)
            ->assertStatus(200)
            ->assertJsonPath('data.po_proxy_cost_items_count', 1)
            ->assertJsonPath('data.approved_invoice_cost_items_count', 0);

        $export = $this->actingAsOwner()->postJson('/api/brand-owner/financial/menu-engineering/export', [
            'branch_id' => $this->branch->id,
            'format_type' => 'excel',
        ])->assertStatus(200);

        $this->assertStringContainsString('/api/v1/brand-owner/reports/exports/', $export->json('data.file_url'));
        $exportRecord = BrandOwnerReportExport::query()->latest('created_at')->firstOrFail();
        Storage::disk('local')->assertExists($exportRecord->file_path);
        Storage::disk('public')->assertMissing($exportRecord->file_path);
        $csv = Storage::disk('local')->get($exportRecord->file_path);
        $this->assertStringContainsString('purchase-order unit price proxy (final invoice cost unavailable)', $csv);
        $this->assertStringNotContainsString('Received purchase prices from closed orders', $csv);
    }

    public function test_profit_vs_cash_does_not_claim_pending_supplier_invoices_are_unpaid_debts(): void
    {
        Expense::factory()->create([
            'branch_manager_id' => $this->manager->id,
            'origin_branch_id' => $this->branch->id,
            'expense_type' => 'single_invoice',
            'status' => 'pending',
            'payment_method' => 'supplier',
            'total_amount' => 1250,
        ]);

        $this->actingAsOwner()->getJson('/api/brand-owner/financial/profit-vs-cash-reconciliation')
            ->assertStatus(200)
            ->assertJsonPath('data.supplier_obligations.total', 1250)
            ->assertJsonPath('data.supplier_obligations.payment_status_confirmed', false)
            ->assertJsonPath('data.supplier_obligations.reason', 'Pending supplier invoices recorded in Assab. Payment status is tracked in the external accounting system.');
    }

    // ----------------------------------------------------------------
    // Authorization
    // ----------------------------------------------------------------

    public function test_financial_endpoints_forbidden_for_non_brand_owner(): void
    {
        $this->actingAs($this->manager, 'sanctum')
            ->getJson('/api/brand-owner/financial/profit-and-loss?branch_id='.$this->branch->id)
            ->assertStatus(403)
            ->assertJsonPath('success', false);
    }
}

