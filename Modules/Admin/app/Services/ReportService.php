<?php

namespace Modules\Admin\Services;

use Illuminate\Support\Carbon;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabSupplier;
use Modules\Admin\Models\Operation;
use Modules\Admin\Services\TenantBranchResolver;
use Modules\Admin\Support\TenantContext;
use Modules\Branch\Models\Branch;
use Modules\Inventory\Services\ConsumptionCostService;

/**
 * Computes the admin report payloads (BACKEND_API_SPEC.md §6.1.8) from the
 * operations ledger. Each reportKey yields a populated, meaningfully-shaped
 * payload — no placeholder stubs. Money stays in integer halalas.
 */
class ReportService
{
    /**
     * @param  array{reportKey:string, period?:array{from?:string,to?:string}, brandIds?:array, restaurantIds?:array, branchIds?:array}  $input
     * @return array<string, mixed>
     */
    public function build(array $input): array
    {
        $key = $input['reportKey'];
        $from = $input['period']['from'] ?? null;
        $to = $input['period']['to'] ?? null;
        // Explicit tenant filter — REQUIRED when build() runs outside an HTTP
        // request (queued jobs), where the Operation BelongsToTenant global scope
        // is inert and would otherwise sum operations across every company.
        $this->companyId = $input['companyId'] ?? null;
        $branchIds = in_array($key, ['pl', 'smart-compare', 'profit-cash', 'breakeven', 'op-profit', 'sales-channel', 'menu-eng'], true)
            ? $this->effectiveBranchIds($input['branchIds'] ?? null)
            : ($input['branchIds'] ?? null);

        $data = match ($key) {
            'pl' => $this->profitLoss($from, $to, $branchIds),
            'sales-channel' => $this->salesByChannel($from, $to, $branchIds),
            'smart-compare' => $this->smartCompare($from, $to, $branchIds),
            'profit-cash' => $this->profitCash($from, $to, $branchIds),
            'breakeven' => $this->breakeven($from, $to, $branchIds),
            'op-profit' => $this->operatingProfit($from, $to, $branchIds),
            'menu-eng' => $this->menuEngineering($from, $to, $branchIds),
            default => $this->profitLoss($from, $to, $branchIds),
        };

        return [
            'reportKey' => $key,
            'period' => ['from' => $from, 'to' => $to],
            'data' => $data,
        ];
    }

    /** Tenant filter set by build() for the current report (null = rely on the global scope). */
    private ?string $companyId = null;

    /** @return string[] */
    private function effectiveBranchIds(?array $requestedBranchIds): array
    {
        $tenant = app(TenantContext::class);
        $companyIds = $this->companyId !== null
            ? [$this->companyId]
            : ($tenant->hasTenant() ? $tenant->companyIds() : []);
        if ($companyIds === [] && $tenant->isGlobalAdmin()) {
            $companyIds = AsabCompany::query()->pluck('id')->all();
        }

        $branches = Branch::query()->whereIn('asab_company_id', $companyIds);
        if ($this->companyId === null) {
            $allowedBranchIds = app(TenantBranchResolver::class)->legacyBranchIds($tenant);
            if ($allowedBranchIds !== null) {
                $branches->whereIn('id', $allowedBranchIds);
            }
        }
        if ($requestedBranchIds !== null) {
            $branches->whereIn('id', $requestedBranchIds);
        }

        return $branches->pluck('id')->all();
    }

    private function scope(?string $from, ?string $to, ?array $branchIds)
    {
        $q = Operation::query();
        if ($this->companyId !== null) {
            $q->where('company_id', $this->companyId);
        }
        if ($from) {
            $q->where('operation_date', '>=', Carbon::parse($from)->startOfDay());
        }
        if ($to) {
            $q->where('operation_date', '<=', Carbon::parse($to)->endOfDay());
        }
        if ($branchIds !== null) {
            $q->whereIn('branch_id', $branchIds);
        }

        return $q;
    }

    private function sum($scope, string $module): int
    {
        return (int) (clone $scope)->where('module_key', $module)->sum('amount');
    }

    /** @return array<string, mixed> */
    private function profitLoss(?string $from, ?string $to, ?array $branchIds): array
    {
        $s = $this->scope($from, $to, $branchIds)->where('status', Operation::STATUS_FINAL);
        $income = $this->sum($s, 'sales');
        $purchases = $this->sum($s, 'purchases');
        $opex = $this->sum($s, 'expenses');
        $waste = $this->sum($s, 'waste');
        $cost = $this->confirmedConsumptionCost($from, $to, $branchIds);
        $cogs = $cost['amount'];
        $gross = $cogs === null ? null : $income - $cogs;
        $net = $gross === null ? null : $gross - $opex - $waste;

        return [
            'income' => $income,
            'purchases' => $purchases,
            'costOfGoodsSold' => $cogs,
            'costOfGoodsSoldStatus' => $cost['status'],
            'costOfGoodsSoldUnavailableReason' => $cost['reason'],
            'grossProfit' => $gross,
            'operatingExpenses' => $opex,
            'waste' => $waste,
            'netProfit' => $net,
            'grossMarginPct' => $gross === null ? null : $this->pct($gross, $income),
            'netMarginPct' => $net === null ? null : $this->pct($net, $income),
            'lines' => [
                ['key' => 'income', 'labelAr' => 'الإيرادات', 'amount' => $income],
                ['key' => 'cogs', 'labelAr' => 'تكلفة البضاعة', 'amount' => $cogs === null ? null : -$cogs],
                ['key' => 'opex', 'labelAr' => 'مصاريف تشغيلية', 'amount' => -$opex],
                ['key' => 'waste', 'labelAr' => 'الهدر', 'amount' => -$waste],
                ['key' => 'net', 'labelAr' => 'صافي الربح', 'amount' => $net],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function salesByChannel(?string $from, ?string $to, ?array $branchIds): array
    {
        $ops = (clone $this->scope($from, $to, $branchIds))
            ->where('status', Operation::STATUS_FINAL)
            ->where('module_key', 'sales')->get(['amount', 'payload']);
        $channels = ['cash' => 0, 'bank' => 0, 'delivery' => 0, 'unclassified' => 0];

        foreach ($ops as $op) {
            $p = $op->payload ?? [];
            $cash = (int) ($p['cash_amount'] ?? $p['cashAmount'] ?? 0);
            $bank = (int) ($p['bank_amount'] ?? $p['bankAmount'] ?? 0);
            $delivery = 0;
            foreach ((array) ($p['delivery_apps'] ?? $p['deliveryApps'] ?? []) as $d) {
                $delivery += (int) (is_array($d) ? ($d['amount'] ?? 0) : $d);
            }
            $classified = $cash + $bank + $delivery;
            $channels['cash'] += $cash;
            $channels['bank'] += $bank;
            $channels['delivery'] += $delivery;
            if ($classified === 0) {
                $channels['unclassified'] += (int) $op->amount;
            }
        }

        $total = array_sum($channels);
        $labels = ['cash' => 'نقدي', 'bank' => 'شبكة/بنك', 'delivery' => 'تطبيقات التوصيل', 'unclassified' => 'غير مصنف'];

        return [
            'total' => $total,
            'channels' => array_values(array_map(fn ($k) => [
                'channel' => $k,
                'labelAr' => $labels[$k],
                'amount' => $channels[$k],
                'pct' => $this->pct($channels[$k], $total),
            ], array_keys($channels))),
        ];
    }

    /** @return array<string, mixed> */
    private function smartCompare(?string $from, ?string $to, ?array $branchIds): array
    {
        $current = $this->periodTotals($from, $to, $branchIds);

        $priorFrom = $priorTo = null;
        if ($from && $to) {
            $f = Carbon::parse($from);
            $t = Carbon::parse($to);
            $lenDays = max(1, (int) $f->diffInDays($t) + 1);
            $priorTo = $f->copy()->subDay()->toDateString();
            $priorFrom = $f->copy()->subDays($lenDays)->toDateString();
        }
        $prior = $this->periodTotals($priorFrom, $priorTo, $branchIds);

        return [
            'current' => $current,
            'prior' => $prior,
            'deltas' => [
                'sales' => $this->delta($current['sales'], $prior['sales']),
                'expenses' => $this->delta($current['expenses'], $prior['expenses']),
                'netProfit' => $this->delta($current['netProfit'], $prior['netProfit']),
            ],
        ];
    }

    /** @return array<string, int|string|null> */
    private function periodTotals(?string $from, ?string $to, ?array $branchIds): array
    {
        $s = $this->scope($from, $to, $branchIds)->where('status', Operation::STATUS_FINAL);
        $sales = $this->sum($s, 'sales');
        $expenses = $this->sum($s, 'expenses');
        $purchases = $this->sum($s, 'purchases');
        $cost = $this->confirmedConsumptionCost($from, $to, $branchIds);

        return [
            'sales' => $sales,
            'expenses' => $expenses,
            'purchases' => $purchases,
            'costOfGoodsSold' => $cost['amount'],
            'costOfGoodsSoldStatus' => $cost['status'],
            'netProfit' => $cost['amount'] === null ? null : $sales - $expenses - $cost['amount'],
        ];
    }

    /** @return array<string, mixed> */
    private function profitCash(?string $from, ?string $to, ?array $branchIds): array
    {
        $s = $this->scope($from, $to, $branchIds)->where('status', Operation::STATUS_FINAL);
        $sales = $this->sum($s, 'sales');
        $expenses = $this->sum($s, 'expenses');
        $cost = $this->confirmedConsumptionCost($from, $to, $branchIds);
        $net = $cost['amount'] === null ? null : $sales - $expenses - $cost['amount'];
        $cash = $this->sum($s, 'cash');

        return [
            'netProfit' => $net,
            'costOfGoodsSold' => $cost['amount'],
            'costOfGoodsSoldStatus' => $cost['status'],
            'costOfGoodsSoldUnavailableReason' => $cost['reason'],
            'cashCollected' => $cash,
            'gap' => $net === null ? null : $net - $cash,
            'note' => 'الفرق بين الربح المحاسبي والنقدية الفعلية',
        ];
    }

    /** @return array<string, mixed> */
    public function breakeven(?string $from, ?string $to, ?array $branchIds): array
    {
        $s = $this->scope($from, $to, $branchIds)->where('status', Operation::STATUS_FINAL);
        $revenue = $this->sum($s, 'sales');
        $fixedCosts = $this->sum($s, 'expenses');
        $cost = $this->confirmedConsumptionCost($from, $to, $branchIds);
        $variableCosts = $cost['amount'];
        $contributionMargin = $variableCosts !== null && $revenue > 0 ? ($revenue - $variableCosts) / $revenue : null;
        $breakevenRevenue = $contributionMargin !== null && $contributionMargin > 0 ? (int) round($fixedCosts / $contributionMargin) : null;

        return [
            'revenue' => $revenue,
            'fixedCosts' => $fixedCosts,
            'variableCosts' => $variableCosts,
            'costOfGoodsSoldStatus' => $cost['status'],
            'costOfGoodsSoldUnavailableReason' => $cost['reason'],
            'contributionMarginPct' => $contributionMargin === null ? null : round($contributionMargin * 100, 2),
            'breakevenRevenue' => $breakevenRevenue,
            'marginOfSafety' => $breakevenRevenue === null ? null : $revenue - $breakevenRevenue,
        ];
    }

    /** @return array<string, mixed> */
    private function operatingProfit(?string $from, ?string $to, ?array $branchIds): array
    {
        $s = $this->scope($from, $to, $branchIds)->where('status', Operation::STATUS_FINAL);
        $revenue = $this->sum($s, 'sales');
        $opex = $this->sum($s, 'expenses');
        $cost = $this->confirmedConsumptionCost($from, $to, $branchIds);
        $cogs = $cost['amount'];
        $operating = $cogs === null ? null : $revenue - $cogs - $opex;

        return [
            'revenue' => $revenue,
            'cogs' => $cogs,
            'costOfGoodsSoldStatus' => $cost['status'],
            'costOfGoodsSoldUnavailableReason' => $cost['reason'],
            'operatingExpenses' => $opex,
            'operatingProfit' => $operating,
            'operatingMarginPct' => $operating === null ? null : $this->pct($operating, $revenue),
        ];
    }

    /** @return array{amount:?int,status:string,reason:?string} */
    private function confirmedConsumptionCost(?string $from, ?string $to, ?array $branchIds): array
    {
        if (! $from || ! $to) {
            return ['amount' => null, 'status' => 'unavailable', 'reason' => 'يجب تحديد بداية ونهاية الفترة'];
        }

        $tenant = app(TenantContext::class);
        $companyIds = $this->companyId !== null
            ? [$this->companyId]
            : ($tenant->hasTenant() ? $tenant->companyIds() : []);
        if ($companyIds === [] && $tenant->isGlobalAdmin()) {
            $companyIds = AsabCompany::query()->pluck('id')->all();
        }
        if ($companyIds === []) {
            return ['amount' => null, 'status' => 'unavailable', 'reason' => 'نطاق الشركة غير متاح'];
        }

        $branches = Branch::query()->whereIn('asab_company_id', $companyIds);
        if ($branchIds !== null) {
            $branches->whereIn('id', $branchIds);
        } elseif ($tenant->branchIds !== []) {
            $branches->whereIn('id', $tenant->branchIds);
        }
        $scopePairs = $branches->get(['id', 'asab_company_id'])->map(fn ($branch) => [
            'companyId' => $branch->asab_company_id,
            'branchId' => $branch->id,
        ])->all();
        return app(ConsumptionCostService::class)->calculate($scopePairs, $from, $to);
    }

    /**
     * §7.5 supplier performance — purchase spend + order count per supplier,
     * ranked by spend. Reads the purchases operations' `payload.supplierId`.
     *
     * @return array<string, mixed>
     */
    public function supplierPerformance(?string $from, ?string $to, ?array $branchIds): array
    {
        $branchIds = $this->effectiveBranchIds($branchIds);
        $ops = (clone $this->scope($from, $to, $branchIds))->where('module_key', 'purchases')->get(['amount', 'payload']);
        $agg = [];
        foreach ($ops as $op) {
            $sid = $op->payload['supplierId'] ?? null;
            if ($sid === null) {
                continue;
            }
            $agg[$sid] ??= ['supplierId' => $sid, 'orderCount' => 0, 'totalHalalas' => 0];
            $agg[$sid]['orderCount']++;
            $agg[$sid]['totalHalalas'] += (int) $op->amount;
        }

        $names = AsabSupplier::whereIn('id', array_keys($agg))->pluck('name', 'id');
        $suppliers = array_map(function ($row) use ($names) {
            $row['supplierName'] = $names[$row['supplierId']] ?? null;

            return $row;
        }, array_values($agg));
        usort($suppliers, fn ($a, $b) => $b['totalHalalas'] <=> $a['totalHalalas']);

        return ['suppliers' => $suppliers];
    }

    /** @return array<string, mixed> */
    public function menuEngineering(?string $from, ?string $to, ?array $branchIds): array
    {
        $ops = (clone $this->scope($from, $to, $branchIds))
            ->where('status', Operation::STATUS_FINAL)
            ->where('module_key', 'sales')->get(['payload']);
        $items = [];
        foreach ($ops as $op) {
            foreach ((array) (($op->payload['items'] ?? $op->payload['products'] ?? [])) as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $name = $item['name'] ?? $item['product'] ?? 'unknown';
                $qty = (int) ($item['qty'] ?? $item['quantity'] ?? 0);
                $revenue = (int) ($item['revenue'] ?? $item['amount'] ?? 0);
                $items[$name] ??= ['name' => $name, 'qty' => 0, 'revenue' => 0];
                $items[$name]['qty'] += $qty;
                $items[$name]['revenue'] += $revenue;
            }
        }
        usort($items, fn ($a, $b) => $b['revenue'] <=> $a['revenue']);

        return [
            'items' => array_values($items),
            'note' => $items ? null : 'لا توجد تفاصيل أصناف في سجلات المبيعات للفترة المحددة',
        ];
    }

    private function pct(int $part, int $whole): float
    {
        return $whole > 0 ? round($part / $whole * 100, 2) : 0.0;
    }

    /** @return array{abs:int, pct:float} */
    private function delta(?int $current, ?int $prior): array
    {
        if ($current === null || $prior === null) {
            return ['abs' => null, 'pct' => null];
        }

        return ['abs' => $current - $prior, 'pct' => $prior !== 0 ? round(($current - $prior) / abs($prior) * 100, 2) : 0.0];
    }
}
