<?php

namespace Modules\BrandOwner\Services\Financial;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\Admin\Services\MobileBranchScopeService;
use Modules\Aggregator\Models\Aggregator;
use Modules\Branch\Models\Branch;
use Modules\BrandOwner\Models\CashSalesTransferRequest;
use Modules\Expense\Models\Expense;
use Modules\Inventory\Models\InventoryStockMovement;
use Modules\Inventory\Services\ConsumptionCostService;
use Modules\Purchase\Models\BranchItem;
use Modules\Purchase\Models\GoodsReceiptItem;
use Modules\Purchase\Models\PurchaseOrderItem;
use Modules\Purchase\Enums\OrderStatus;
use Modules\Purchase\Services\DirectPurchaseReceiptService;
use Modules\Purchase\Services\ReceiptPriceApprovalService;
use Modules\Shift\Models\CashierShift;
use Modules\Shift\Models\ShiftSalesBreakdown;

/**
 * Single source of truth for every Brand Owner financial report.
 *
 * All eight financial reports (P&L, sales-channel, smart-comparison, break-even,
 * operational profitability, menu engineering, profit-vs-cash, and the two
 * simulators) read their numbers through this one service so a figure is
 * computed identically everywhere.
 *
 * DATA MODEL MAPPING (this backend is the legacy mobile world — there is no POS
 * transaction table, so figures are derived from the tables that DO exist):
 *
 *  - Revenue / turnover ....... SUM(cashier_shifts.total_sales)  (per branch, per
 *                               period; branch via shifts.branch_id, window on
 *                               cashier_shifts.shift_date)
 *  - Sales by channel ......... shift_sales_breakdown.amount grouped by
 *                               aggregator_id (an aggregator IS a sales channel;
 *                               commission_rate lives on the aggregator)
 *  - Direct cost (COGS) ....... confirmed imported normal consumption valued at
 *                               approved monthly inventory cost
 *  - Operating / G&A .......... approved quick_cash expenses
 *  - Item selling price ....... branch_item.price (branch-specific)
 *
 * PRODUCTION COST:
 *  - Approved invoice / received cost: latest closed-order receipt movements
 *    (including approved INVOICE_VALUE_ADJUSTMENT) or authorized direct invoice
 *    line price, even when it exceeds the selling price.
 *  - PO-price proxy: purchase_order_items.unit_price when no finalized invoice
 *    cost is available on the closed order.
 *  - Estimate: branch_item.price * self::COST_RATIO only when no positive purchase
 *    cost is available. Consumers expose the estimate's provenance.
 *
 * DOCUMENTED DERIVATIONS (no dedicated source column exists for these):
 *  - Fixed-cost split ......... operating expenses apportioned by
 *                               self::FIXED_COST_SPLIT (rent / salaries / insurance)
 * These are centralised here (not scattered across reports) and clearly flagged
 * so a real source can replace them in one place later.
 */
class FinancialDataService
{
    /** Expense types treated as direct cost / COGS (supplier purchases). */
    public const DIRECT_COST_TYPES = ['single_invoice', 'grouped_invoice'];

    /** Expense types treated as operating / G&A spend. */
    public const OPERATING_TYPES = ['quick_cash'];

    /** Assumed production cost as a fraction of selling price (see class doc). */
    public const COST_RATIO = 0.40;

    /** How operating spend is apportioned into fixed-cost buckets (sums to 1.0). */
    public const FIXED_COST_SPLIT = [
        'rent_and_utilities' => 0.40,
        'salaries' => 0.50,
        'insurance_and_licenses' => 0.10,
    ];

    // ----------------------------------------------------------------
    // Period + branch resolution
    // ----------------------------------------------------------------

    /**
     * Resolve a year/month (defaulting to the current month) into a bounded window.
     *
     * @return array{start: Carbon, end: Carbon, year: int, month: int, month_name: string}
     */
    public function resolvePeriod(?int $year, ?int $month): array
    {
        $year = $year ?: (int) now()->year;
        $month = $month ?: (int) now()->month;

        $start = Carbon::create($year, $month, 1)->startOfMonth();
        $end = (clone $start)->endOfMonth();

        return [
            'start' => $start,
            'end' => $end,
            'year' => $year,
            'month' => $month,
            'month_name' => $start->format('F'),
        ];
    }

    public function monthName(int $month): string
    {
        return Carbon::create(2000, max(1, min(12, $month)), 1)->format('F');
    }

    /**
     * The calendar month immediately before the given one.
     *
     * @return array{year: int, month: int, month_name: string}
     */
    public function previousMonth(int $year, int $month): array
    {
        $prev = Carbon::create($year, $month, 1)->subMonthNoOverflow();

        return [
            'year' => (int) $prev->year,
            'month' => (int) $prev->month,
            'month_name' => $prev->format('F'),
        ];
    }

    /** Find a branch by id, or fall back to the first branch (alphabetical). */
    public function resolveBranch(?string $branchId): ?Branch
    {
        return ! empty($branchId)
            ? Branch::query()->find($branchId)
            : Branch::query()->orderBy('name')->first();
    }

    public function branchName(?string $branchId): ?string
    {
        if (empty($branchId)) {
            return null;
        }

        return Branch::query()->whereKey($branchId)->value('name');
    }

    /**
     * Resolve the effective branch for a report: the requested branch when a valid
     * id is supplied, otherwise the first branch (alphabetical) as a sensible
     * default so brand-owner dashboards always render a real branch's figures.
     * An unknown id also falls back to the first branch rather than silently
     * aggregating every branch.
     *
     * @return array{id: ?string, name: ?string} both null only when no branch exists
     */
    public function resolveBranchRef(?string $branchId): array
    {
        $branch = $this->resolveBranch($branchId) ?? $this->resolveBranch(null);

        return [
            'id' => $branch ? (string) $branch->id : null,
            'name' => $branch ? (string) $branch->name : null,
        ];
    }

    /**
     * Resolve the branch a comparison runs against: the requested branch when a
     * valid id is supplied, otherwise the first branch (alphabetical) that is not
     * $excludeId — so a branch-vs-branch comparison still renders when the caller
     * omits the second branch. Both keys are null when no other branch exists.
     *
     * @return array{id: ?string, name: ?string}
     */
    public function resolveComparedBranchRef(?string $comparedBranchId, ?string $excludeId): array
    {
        $branch = ! empty($comparedBranchId) ? $this->resolveBranch($comparedBranchId) : null;

        $branch ??= Branch::query()
            ->when($excludeId, fn (Builder $q) => $q->whereKeyNot($excludeId))
            ->orderBy('name')
            ->first();

        return [
            'id' => $branch ? (string) $branch->id : null,
            'name' => $branch ? (string) $branch->name : null,
        ];
    }

    /**
     * Flat branch list [{id, name}] — optionally restricted to one branch
     * (branch-manager callers pass their own id; brand owners pass null).
     *
     * @return array<int, array{id: string, name: string}>
     */
    public function branches(?string $branchId = null): array
    {
        return Branch::query()
            ->when($branchId, fn (Builder $q) => $q->whereKey($branchId))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Branch $b) => ['id' => (string) $b->id, 'name' => (string) $b->name])
            ->all();
    }

    // ----------------------------------------------------------------
    // Revenue (cashier_shifts)
    // ----------------------------------------------------------------

    public function totalRevenue(?string $branchId, Carbon $start, Carbon $end): float
    {
        return (float) $this->shiftQuery($branchId, $start, $end)->sum('total_sales');
    }

    public function netRevenue(?string $branchId, Carbon $start, Carbon $end): float
    {
        return (float) $this->shiftQuery($branchId, $start, $end)->sum('net_sales');
    }

    public function vatCollected(?string $branchId, Carbon $start, Carbon $end): float
    {
        return (float) $this->shiftQuery($branchId, $start, $end)->sum('vat_amount');
    }

    /** Order count — proxied by the number of channel sales breakdown rows. */
    public function orderCount(?string $branchId, Carbon $start, Carbon $end): int
    {
        return (int) $this->breakdownQuery($branchId, $start, $end)->count();
    }

    /** Base cashier-shift query scoped to a branch (via shift) and date window. */
    private function shiftQuery(?string $branchId, Carbon $start, Carbon $end): Builder
    {
        return CashierShift::query()
            ->whereBetween('shift_date', [$start->toDateString(), $end->toDateString()])
            ->when($branchId, fn (Builder $q) => $q->whereHas(
                'shift',
                fn (Builder $s) => $s->where('branch_id', $branchId)
            ));
    }

    // ----------------------------------------------------------------
    // Sales channels (shift_sales_breakdown → aggregator)
    // ----------------------------------------------------------------

    /**
     * Sales grouped by channel (aggregator) for the window.
     *
     * @return Collection<int, array{
     *   aggregator_id: string, name: string, code: ?string, logo_url: ?string,
     *   commission_rate: float, amount: float, order_count: int
     * }>
     */
    public function channelSales(?string $branchId, Carbon $start, Carbon $end): Collection
    {
        return $this->breakdownQuery($branchId, $start, $end)
            ->with('aggregator:id,name,code,logo,commission_rate')
            ->get(['id', 'aggregator_id', 'amount'])
            ->groupBy('aggregator_id')
            ->map(function (Collection $rows) {
                $aggregator = $rows->first()->aggregator;
                $amount = (float) $rows->sum('amount');
                $rate = (float) ($aggregator->commission_rate ?? 0);

                return [
                    'aggregator_id' => (string) $rows->first()->aggregator_id,
                    'name' => (string) ($aggregator->name ?? 'Unknown'),
                    'code' => $aggregator->code ?? null,
                    'logo_url' => $aggregator && $aggregator->logo ? asset('storage/'.$aggregator->logo) : null,
                    'commission_rate' => $rate,
                    'amount' => $amount,
                    'order_count' => $rows->count(),
                ];
            })
            ->sortByDesc('amount')
            ->values();
    }

    /** Base breakdown query scoped to a branch (via shift) and shift date window. */
    private function breakdownQuery(?string $branchId, Carbon $start, Carbon $end): Builder
    {
        return ShiftSalesBreakdown::query()
            ->whereHas('cashierShift', function (Builder $q) use ($branchId, $start, $end) {
                $q->whereBetween('shift_date', [$start->toDateString(), $end->toDateString()])
                    ->when($branchId, fn (Builder $qq) => $qq->whereHas(
                        'shift',
                        fn (Builder $s) => $s->where('branch_id', $branchId)
                    ));
            });
    }

    // ----------------------------------------------------------------
    // Costs (expenses)
    // ----------------------------------------------------------------

    public function directCost(?string $branchId, Carbon $start, Carbon $end): float
    {
        return (float) $this->expenseQuery($branchId, $start, $end)
            ->whereIn('expense_type', self::DIRECT_COST_TYPES)
            ->sum('total_amount');
    }

    public function operatingExpenses(?string $branchId, Carbon $start, Carbon $end): float
    {
        return (float) $this->expenseQuery($branchId, $start, $end)
            ->whereIn('expense_type', self::OPERATING_TYPES)
            ->sum('total_amount');
    }

    public function totalExpenses(?string $branchId, Carbon $start, Carbon $end): float
    {
        return $this->directCost($branchId, $start, $end)
            + $this->operatingExpenses($branchId, $start, $end);
    }

    /** VAT paid on approved expenses (input tax) — used by zakat/tax provisioning. */
    public function expenseVat(?string $branchId, Carbon $start, Carbon $end): float
    {
        return (float) $this->expenseQuery($branchId, $start, $end)->sum('vat_amount');
    }

    /**
     * Approved base expense query scoped to a branch and creation window.
     *
     * F-01 / FU-02: a branch filter matches the expense's IMMUTABLE
     * origin_branch_id (captured at creation), NOT the manager's current branch —
     * so a manager reassignment cannot retroactively move an expense into or out
     * of a branch's financial statements. A null branch is whole-brand (unchanged).
     */
    private function expenseQuery(?string $branchId, Carbon $start, Carbon $end): Builder
    {
        return Expense::query()
            ->where('status', 'approved')
            ->whereBetween('created_at', [$start, $end])
            ->when($branchId, fn (Builder $q) => $q->where('origin_branch_id', $branchId));
    }

    /**
     * Unpaid supplier obligations — invoice-type expenses still pending, paid via
     * a supplier, within the window.
     *
     * @return array{total: float, items: array<int, array{name: string, amount: float}>}
     */
    public function supplierObligations(?string $branchId, Carbon $start, Carbon $end): array
    {
        $rows = Expense::query()
            ->with('supplier:id,name')
            ->where('status', 'pending')
            ->where('payment_method', 'supplier')
            ->whereIn('expense_type', self::DIRECT_COST_TYPES)
            ->whereBetween('created_at', [$start, $end])
            // F-01 / FU-02: match the immutable origin branch, not the manager's current branch.
            ->when($branchId, fn (Builder $q) => $q->where('origin_branch_id', $branchId))
            ->get(['id', 'supplier_id', 'total_amount']);

        $items = $rows
            ->groupBy('supplier_id')
            ->map(fn (Collection $g) => [
                'name' => (string) ($g->first()->supplier?->name ?? 'Unknown supplier'),
                'amount' => (float) $g->sum('total_amount'),
            ])
            ->sortByDesc('amount')
            ->values()
            ->all();

        return [
            'total' => (float) $rows->sum('total_amount'),
            'items' => $items,
        ];
    }

    // ----------------------------------------------------------------
    // Derived cost structure
    // ----------------------------------------------------------------

    /**
     * Estimated fixed-cost breakdown. This backend has no rent/salary ledger, so
     * operating (quick_cash) spend is apportioned by self::FIXED_COST_SPLIT.
     *
     * @return array{rent_and_utilities: float, salaries: float, insurance_and_licenses: float, total_fixed: float, is_estimated: bool, source: string}
     */
    public function fixedCosts(?string $branchId, Carbon $start, Carbon $end): array
    {
        $operating = $this->operatingExpenses($branchId, $start, $end);

        $rent = round($operating * self::FIXED_COST_SPLIT['rent_and_utilities'], 2);
        $salaries = round($operating * self::FIXED_COST_SPLIT['salaries'], 2);
        $insurance = round($operating * self::FIXED_COST_SPLIT['insurance_and_licenses'], 2);

        return [
            'rent_and_utilities' => $rent,
            'salaries' => $salaries,
            'insurance_and_licenses' => $insurance,
            'total_fixed' => round($rent + $salaries + $insurance, 2),
            'is_estimated' => true,
            'source' => 'quick_cash_expenses_apportioned_40_50_10',
        ];
    }

    /**
     * Full P&L rollup for a branch + window.
     *
     * @return array{
     *   turnover: float, direct_cost: ?float, gross_profit: ?float,
     *   operating_expenses: float, total_cost: ?float, net_profit: ?float,
     *   profit_margin: ?float, is_profit: ?bool, cogs_status: string,
     *   cogs_unavailable_reason: ?string
     * }
     */
    public function profitAndLoss(?string $branchId, Carbon $start, Carbon $end): array
    {
        $turnover = $this->totalRevenue($branchId, $start, $end);
        $cogs = $this->consumptionCostOfGoodsSold($branchId, $start, $end);
        $directCost = $cogs['amount'];
        $operating = $this->operatingExpenses($branchId, $start, $end);

        $grossProfit = $directCost === null ? null : round($turnover - $directCost, 2);
        $totalCost = $directCost === null ? null : round($directCost + $operating, 2);
        $netProfit = $totalCost === null ? null : round($turnover - $totalCost, 2);

        return [
            'turnover' => round($turnover, 2),
            'direct_cost' => $directCost === null ? null : round($directCost, 2),
            'gross_profit' => $grossProfit,
            'operating_expenses' => round($operating, 2),
            'total_cost' => $totalCost,
            'net_profit' => $netProfit,
            'profit_margin' => $netProfit === null ? null : $this->ratio($netProfit, $turnover),
            'is_profit' => $netProfit === null ? null : $netProfit >= 0,
            'cogs_status' => $cogs['status'],
            'cogs_unavailable_reason' => $cogs['reason'],
        ];
    }

    /**
     * Value confirmed imported normal consumption using approved monthly costs.
     * A report is unavailable when any scoped branch/day or required cost is
     * missing, partial, or unapproved.
     *
     * @return array{amount: ?float, status: string, reason: ?string}
     */
    public function consumptionCostOfGoodsSold(?string $branchId, Carbon $start, Carbon $end): array
    {
        $actor = auth()->user();
        if ($actor === null) {
            return $this->unavailableConsumptionCost('The authenticated brand scope is unavailable.');
        }

        $allowedBranchIds = app(MobileBranchScopeService::class)->visibleBranchIds($actor);
        if ($branchId !== null && ! in_array($branchId, $allowedBranchIds, true)) {
            return $this->unavailableConsumptionCost('The selected branch is outside the authenticated brand scope.');
        }

        $scopedBranchIds = $branchId === null ? $allowedBranchIds : [$branchId];
        if ($scopedBranchIds === []) {
            return $this->unavailableConsumptionCost('No branches are linked to the authenticated brand scope.');
        }

        $branches = Branch::query()
            ->whereIn('id', $scopedBranchIds)
            ->get(['id', 'asab_company_id']);

        if ($branches->isEmpty()) {
            return $this->unavailableConsumptionCost('No branch is available for the selected scope.');
        }

        $scopePairs = [];
        foreach ($branches as $branch) {
            if (empty($branch->asab_company_id)) {
                return $this->unavailableConsumptionCost('The branch is not linked to a company consumption import.');
            }

            $scopePairs[] = [
                'companyId' => (string) $branch->asab_company_id,
                'branchId' => (string) $branch->id,
            ];
        }

        $cost = app(ConsumptionCostService::class)->calculate(
            $scopePairs,
            $start->toDateString(),
            $end->toDateString(),
        );

        return [
            'amount' => $cost['amount'] === null ? null : round($cost['amount'] / 100, 2),
            'status' => $cost['status'],
            'reason' => $cost['reason'],
        ];
    }

    /** @return array{amount: null, status: string, reason: string} */
    private function unavailableConsumptionCost(string $reason): array
    {
        return ['amount' => null, 'status' => 'unavailable', 'reason' => $reason];
    }

    // ----------------------------------------------------------------
    // Cash + inventory + workforce (for profit-vs-cash / operational reports)
    // ----------------------------------------------------------------

    /** Cash actually handed to the owner in the window (approved cash transfers). */
    public function cashOnHand(?string $branchId, Carbon $start, Carbon $end): float
    {
        return (float) CashSalesTransferRequest::query()
            ->where('status', 'approved')
            ->whereBetween('handover_date', [$start, $end])
            ->when($branchId, fn (Builder $q) => $q->where('branch_id', $branchId))
            ->sum('handover_amount');
    }

    /** Book value of on-hand inventory = SUM(branch_item.price * quantity). */
    public function inventoryValue(?string $branchId): float
    {
        return (float) BranchItem::query()
            ->when($branchId, fn (Builder $q) => $q->where('branch_id', $branchId))
            ->get(['price', 'quantity'])
            ->sum(fn (BranchItem $bi) => (float) $bi->price * (float) $bi->quantity);
    }

    /** Head-count backing the branch(es): active branch managers + cashiers. */
    public function employeeCount(?string $branchId): int
    {
        $managers = \Modules\BranchManagers\Models\BranchManager::query()
            ->when($branchId, fn (Builder $q) => $q->where('branch_id', $branchId))
            ->count();

        $cashiers = \Modules\Cashier\Models\Cashier::query()
            ->when($branchId, fn (Builder $q) => $q->where('branch_id', $branchId))
            ->count();

        return max(1, $managers + $cashiers);
    }

    // ----------------------------------------------------------------
    // Items / menu
    // ----------------------------------------------------------------

    /**
     * Branch items with their catalog item eager-loaded, for menu engineering
     * and the price simulator.
     *
     * @return Collection<int, BranchItem>
     */
    public function branchItems(?string $branchId): Collection
    {
        return BranchItem::query()
            ->with('item:id,name,category,subcategory,logo,is_active')
            ->when($branchId, fn (Builder $q) => $q->where('branch_id', $branchId))
            ->whereHas('item', fn (Builder $q) => $q->where('is_active', true))
            ->get();
    }

    /**
     * Latest purchase unit cost per item id, preferring approved invoice /
     * received movement cost over the original PO unit price.
     *
     * @param  array<int, string|null>  $itemIds
     * @return array<string, float> item_id => unit_price
     */
    public function latestPurchaseUnitCosts(array $itemIds, ?string $branchId = null): array
    {
        return collect($this->latestPurchaseCostDetails($itemIds, $branchId))
            ->map(fn (array $details) => $details['cost'])
            ->all();
    }

    /**
     * Latest purchase unit cost and provenance per item id for a branch.
     *
     * @param  array<int, string|null>  $itemIds
     * @return array<string, array{cost: float, is_estimated: bool, source: string}>
     */
    public function latestPurchaseCostDetails(array $itemIds, ?string $branchId = null): array
    {
        $itemIds = array_values(array_unique(array_filter($itemIds)));

        if (empty($itemIds) || empty($branchId)) {
            return [];
        }

        $latestPoItems = PurchaseOrderItem::query()
            ->whereIn('item_id', $itemIds)
            ->where('quantity_received', '>', 0)
            ->whereHas('purchaseOrder', fn (Builder $query) => $query
                ->where('branch_id', $branchId)
                ->where('status', OrderStatus::CLOSED->value))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get(['id', 'item_id', 'unit_price'])
            ->unique('item_id')
            ->keyBy('item_id');

        if ($latestPoItems->isEmpty()) {
            return [];
        }

        $poItemIds = $latestPoItems->pluck('id')->all();
        $latestReceiptItems = GoodsReceiptItem::query()
            ->with(['goodsReceipt.invoice', 'goodsReceipt.purchaseOrder.branch'])
            ->whereIn('purchase_order_item_id', $poItemIds)
            ->where('quantity_received', '>', 0)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->unique('purchase_order_item_id')
            ->keyBy('purchase_order_item_id');

        $receiptIds = $latestReceiptItems
            ->pluck('goods_receipt_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $movementsByReceiptAndItem = $receiptIds === []
            ? collect()
            : InventoryStockMovement::query()
                ->where('branch_id', $branchId)
                ->whereIn('item_id', $itemIds)
                ->whereIn('source_type', ['goods_receipt', 'goods_receipt_excess_release'])
                ->whereIn('source_id', $receiptIds)
                ->whereIn('movement_type', ['purchase_in', 'purchase_cost_adjustment'])
                ->get(['source_id', 'item_id', 'movement_type', 'qty_delta', 'total_cost_halalas', 'cost_source', 'meta'])
                ->groupBy(fn (InventoryStockMovement $m) => $m->source_id.'|'.$m->item_id);

        $directService = app(DirectPurchaseReceiptService::class);
        $priceApprovalService = app(ReceiptPriceApprovalService::class);

        $details = [];
        foreach ($latestPoItems as $itemId => $poItem) {
            /** @var GoodsReceiptItem|null $receiptItem */
            $receiptItem = $latestReceiptItems->get($poItem->id);
            $receipt = $receiptItem?->goodsReceipt;

            if ($receiptItem !== null && $receipt !== null) {
                $movements = $movementsByReceiptAndItem
                    ->get($receipt->id.'|'.$itemId, collect())
                    ->filter(function (InventoryStockMovement $m) use ($receiptItem): bool {
                        $lineId = $m->meta['goods_receipt_item_id'] ?? null;

                        return $lineId === null || (string) $lineId === (string) $receiptItem->id;
                    });

                $postedQty = (float) $movements->where('movement_type', 'purchase_in')->sum('qty_delta');
                $totalCostHalalas = (int) $movements->sum('total_cost_halalas');
                $meta = is_array($receipt->cost_adjustment_meta) ? $receipt->cost_adjustment_meta : [];
                $hasInvoiceAdjustment = $movements->contains('cost_source', 'INVOICE_VALUE_ADJUSTMENT');
                $hasCleanInvoice = $receipt->invoice !== null
                    && empty($meta['pending_price_deltas'])
                    && empty($meta['awaiting_corrected_document']);

                if ($postedQty > 0 && $totalCostHalalas > 0) {
                    $details[$itemId] = [
                        'cost' => round(($totalCostHalalas / 100) / $postedQty, 2),
                        'is_estimated' => false,
                        'source' => ($hasInvoiceAdjustment || $hasCleanInvoice)
                            ? 'latest_approved_invoice_cost'
                            : 'latest_purchase_order_item',
                    ];

                    continue;
                }

                if ($receipt->invoice !== null && $directService->supports($receipt)) {
                    $directPrice = $directService->priceFor($receipt, $receiptItem);
                    $authorizedLines = $priceApprovalService->authorizedLines($receipt, $receipt->invoice);
                    if ($directPrice !== null && $directPrice->isPositive() && in_array((string) $receiptItem->id, $authorizedLines, true)) {
                        $details[$itemId] = [
                            'cost' => round((float) (string) $directPrice, 2),
                            'is_estimated' => false,
                            'source' => 'latest_approved_invoice_cost',
                        ];

                        continue;
                    }
                }
            }

            if ((float) $poItem->unit_price > 0) {
                $details[$itemId] = [
                    'cost' => round((float) $poItem->unit_price, 2),
                    'is_estimated' => false,
                    'source' => 'latest_purchase_order_item',
                ];
            }
        }

        return $details;
    }

    /**
     * Resolve an item's production cost without hiding an actual loss.
     */
    public function resolveItemCost(float $price, ?float $purchaseCost): float
    {
        return $this->resolveItemCostDetails($price, $purchaseCost)['cost'];
    }

    /**
     * @param  array{cost: float, is_estimated: bool, source: string}|float|null  $purchaseCost
     * @return array{cost: float, is_estimated: bool, source: string}
     */
    public function resolveItemCostDetails(float $price, float|array|null $purchaseCost): array
    {
        if (is_array($purchaseCost) && ($purchaseCost['cost'] ?? 0) > 0) {
            return [
                'cost' => round((float) $purchaseCost['cost'], 2),
                'is_estimated' => (bool) ($purchaseCost['is_estimated'] ?? false),
                'source' => (string) ($purchaseCost['source'] ?? 'latest_purchase_order_item'),
            ];
        }

        if (is_numeric($purchaseCost) && $purchaseCost > 0) {
            return [
                'cost' => round((float) $purchaseCost, 2),
                'is_estimated' => false,
                'source' => 'latest_purchase_order_item',
            ];
        }

        return [
            'cost' => $this->productionCost($price),
            'is_estimated' => true,
            'source' => 'selling_price_times_0_40_estimate',
        ];
    }

    /** Convenience single-item production cost (one purchase lookup + fallback). */
    public function itemProductionCost(?string $itemId, float $price): float
    {
        $map = $itemId ? $this->latestPurchaseUnitCosts([$itemId]) : [];

        return $this->resolveItemCost($price, $map[$itemId] ?? null);
    }

    /** COST_RATIO estimate of production cost for a selling price (fallback). */
    public function productionCost(float $price): float
    {
        return round($price * self::COST_RATIO, 2);
    }

    // ----------------------------------------------------------------
    // Math helpers
    // ----------------------------------------------------------------

    /** Signed period-over-period percentage change, 2 decimals. */
    public function percentageChange(float $current, float $previous): float
    {
        if ($previous == 0.0) {
            return $current > 0.0 ? 100.0 : 0.0;
        }

        return round((($current - $previous) / $previous) * 100, 2);
    }

    /** part / whole as a percentage (0 when whole is 0), 2 decimals. */
    public function ratio(float $part, float $whole): float
    {
        return $whole == 0.0 ? 0.0 : round(($part / $whole) * 100, 2);
    }
}
