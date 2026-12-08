<?php

namespace Modules\Admin\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Admin\Models\AsabCompany;
use Modules\Admin\Models\AsabSupplier;
use Modules\Admin\Models\Operation;
use Modules\Admin\Services\TenantBranchResolver;
use Modules\Admin\Support\TenantContext;
use Modules\Branch\Models\Branch;
use Modules\Inventory\Services\ConsumptionCostService;
use Modules\Purchase\Models\ReturnOrder;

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
     * Supplier invoice value is based on final-approved purchase operations
     * linked to real invoice records. Pending, interim-approved and rejected
     * orders remain separately visible; these workflow values are not payment
     * status. Final-approved return ledger operations adjust the supplier once.
     *
     * @return array<string, mixed>
     */
    public function supplierPerformance(?string $from, ?string $to, ?array $branchIds): array
    {
        $branchIds = $this->effectiveBranchIds($branchIds);
        $agg = [];

        $grammar = DB::connection()->getQueryGrammar();
        $supplierExpression = $grammar->wrap('payload->supplierId');
        $operationsTable = (new Operation())->getTable();
        $invoiceIdLinkExpression = match (DB::connection()->getDriverName()) {
            'mysql' => "(
                JSON_UNQUOTE(JSON_EXTRACT({$operationsTable}.payload, '$.invoiceId')) = report_invoice.id
                OR JSON_SEARCH({$operationsTable}.payload, 'one', report_invoice.id, NULL, '$.purchaseFinancialReview.evidence[*].invoiceId') IS NOT NULL
            )",
            'sqlite' => "(
                json_extract({$operationsTable}.payload, '$.invoiceId') = report_invoice.id
                OR EXISTS (
                    SELECT 1
                    FROM json_each(json_extract({$operationsTable}.payload, '$.purchaseFinancialReview.evidence')) AS report_evidence
                    WHERE json_extract(report_evidence.value, '$.invoiceId') = report_invoice.id
                )
            )",
            default => "report_invoice.id = {$grammar->wrap('payload->invoiceId')}",
        };
        $purchaseStatusSources = (clone $this->scope($from, $to, $branchIds))
            ->where("{$operationsTable}.module_key", 'purchases')
            ->where("{$operationsTable}.source_module", 'purchase')
            ->whereNotNull("{$operationsTable}.source_id")
            ->whereIn("{$operationsTable}.status", [
                Operation::STATUS_PENDING,
                Operation::STATUS_APPROVED,
                Operation::STATUS_REJECTED,
                Operation::STATUS_FINAL,
            ])
            ->whereRaw("{$supplierExpression} IS NOT NULL AND {$supplierExpression} <> ''")
            // A rejected order is resubmitted as a new Operation with this link
            // to the locked historical attempt. Report the live source state,
            // while retaining the rejected row in the ledger and audit history.
            ->whereNotExists(function ($superseding) use ($operationsTable, $grammar): void {
                $supersedingAlias = 'report_superseding_purchase';
                $superseding->selectRaw('1')
                    ->from("{$operationsTable} AS {$supersedingAlias}")
                    ->whereColumn("{$supersedingAlias}.company_id", "{$operationsTable}.company_id")
                    ->whereColumn("{$supersedingAlias}.branch_id", "{$operationsTable}.branch_id")
                    ->whereColumn("{$supersedingAlias}.source_id", "{$operationsTable}.source_id")
                    ->where("{$supersedingAlias}.module_key", 'purchases')
                    ->where("{$supersedingAlias}.source_module", 'purchase')
                    ->whereNull("{$supersedingAlias}.deleted_at")
                    ->whereRaw(
                        $grammar->wrap("{$supersedingAlias}.payload->supersedesOperationId")
                        .' = '.$grammar->wrap("{$operationsTable}.id")
                    );
            })
            ->selectRaw("{$supplierExpression} AS supplier_id")
            ->addSelect("{$operationsTable}.source_id AS source_id")
            ->addSelect("{$operationsTable}.status AS status")
            ->selectRaw("MAX({$operationsTable}.amount) AS amount")
            ->groupByRaw($supplierExpression)
            ->groupBy("{$operationsTable}.source_id", "{$operationsTable}.status");

        // Collapse duplicate rows for a single source/status before adding
        // order values. The source_id stays distinct across every status bucket.
        $purchases = DB::query()
            ->fromSub($purchaseStatusSources, 'purchase_status_sources')
            ->select('supplier_id')
            ->selectRaw('COUNT(DISTINCT source_id) AS order_count')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS pending_order_count', [Operation::STATUS_PENDING])
            ->selectRaw('SUM(CASE WHEN status = ? THEN amount ELSE 0 END) AS pending_order_halalas', [Operation::STATUS_PENDING])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS awaiting_final_approval_order_count', [Operation::STATUS_APPROVED])
            ->selectRaw('SUM(CASE WHEN status = ? THEN amount ELSE 0 END) AS awaiting_final_approval_order_halalas', [Operation::STATUS_APPROVED])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS rejected_order_count', [Operation::STATUS_REJECTED])
            ->selectRaw('SUM(CASE WHEN status = ? THEN amount ELSE 0 END) AS rejected_order_halalas', [Operation::STATUS_REJECTED])
            ->groupBy('supplier_id')
            ->get();

        foreach ($purchases as $row) {
            $sid = (string) $row->supplier_id;
            $agg[$sid] = [
                'supplierId' => $sid,
                'invoiceCount' => 0,
                'netValueOfApprovedInvoicesHalalas' => 0,
                'orderCount' => (int) $row->order_count,
                'pendingOrderCount' => (int) $row->pending_order_count,
                'pendingOrderValueHalalas' => (int) $row->pending_order_halalas,
                'awaitingFinalApprovalOrderCount' => (int) $row->awaiting_final_approval_order_count,
                'awaitingFinalApprovalOrderValueHalalas' => (int) $row->awaiting_final_approval_order_halalas,
                'rejectedOrderCount' => (int) $row->rejected_order_count,
                'rejectedOrderValueHalalas' => (int) $row->rejected_order_halalas,
            ];
        }

        $approvedInvoiceExists = function ($query) use ($supplierExpression, $operationsTable, $invoiceIdLinkExpression): void {
            $query->selectRaw('1')
                ->from('purchase_orders as report_order')
                ->join('purchase_invoices as report_invoice', 'report_invoice.purchase_order_id', '=', 'report_order.id')
                ->join('branches as report_branch', 'report_branch.id', '=', 'report_order.branch_id')
                ->whereColumn('report_order.id', "{$operationsTable}.source_id")
                ->whereColumn('report_order.branch_id', "{$operationsTable}.branch_id")
                ->whereColumn('report_branch.asab_company_id', "{$operationsTable}.company_id")
                ->whereColumn('report_invoice.supplier_id', DB::raw($supplierExpression))
                ->whereRaw($invoiceIdLinkExpression)
                ->whereNull('report_order.deleted_at')
                ->whereNull('report_invoice.deleted_at');
        };

        // The bridge keeps one live operation per purchase source. Group here by
        // source_id as an additional safeguard so a duplicate final ledger row
        // cannot double-count an invoice value.
        $approvedPurchaseOrders = (clone $this->scope($from, $to, $branchIds))
            ->where("{$operationsTable}.module_key", 'purchases')
            ->where("{$operationsTable}.source_module", 'purchase')
            ->where("{$operationsTable}.status", Operation::STATUS_FINAL)
            ->whereNotNull("{$operationsTable}.source_id")
            ->whereRaw("{$supplierExpression} IS NOT NULL AND {$supplierExpression} <> ''")
            ->whereExists($approvedInvoiceExists)
            ->selectRaw("{$operationsTable}.source_id AS source_id")
            ->selectRaw("{$supplierExpression} AS supplier_id")
            ->selectRaw("MAX({$operationsTable}.amount) AS amount")
            ->groupBy("{$operationsTable}.source_id")
            ->groupByRaw($supplierExpression);

        $approvedInvoiceTotals = DB::query()
            ->fromSub($approvedPurchaseOrders, 'approved_purchase_orders')
            ->select('supplier_id')
            ->selectRaw('SUM(amount) AS approved_invoice_halalas')
            ->groupBy('supplier_id')
            ->get();

        foreach ($approvedInvoiceTotals as $row) {
            $sid = (string) $row->supplier_id;
            $agg[$sid] ??= [
                'supplierId' => $sid,
                'invoiceCount' => 0,
                'netValueOfApprovedInvoicesHalalas' => 0,
                'orderCount' => 0,
                'pendingOrderCount' => 0,
                'pendingOrderValueHalalas' => 0,
                'awaitingFinalApprovalOrderCount' => 0,
                'awaitingFinalApprovalOrderValueHalalas' => 0,
                'rejectedOrderCount' => 0,
                'rejectedOrderValueHalalas' => 0,
            ];
            $agg[$sid]['netValueOfApprovedInvoicesHalalas'] = (int) $row->approved_invoice_halalas;
        }

        $approvedInvoiceCountQuery = clone $this->scope($from, $to, null);
        if ($branchIds !== null) {
            $approvedInvoiceCountQuery->whereIn("{$operationsTable}.branch_id", $branchIds);
        }

        $approvedInvoiceCounts = $approvedInvoiceCountQuery
            ->where("{$operationsTable}.module_key", 'purchases')
            ->where("{$operationsTable}.source_module", 'purchase')
            ->where("{$operationsTable}.status", Operation::STATUS_FINAL)
            ->whereRaw("{$supplierExpression} IS NOT NULL AND {$supplierExpression} <> ''")
            ->join('purchase_orders as report_order', 'report_order.id', '=', "{$operationsTable}.source_id")
            ->join('branches as report_branch', 'report_branch.id', '=', 'report_order.branch_id')
            ->join('purchase_invoices as report_invoice', 'report_invoice.purchase_order_id', '=', 'report_order.id')
            ->whereColumn('report_order.branch_id', "{$operationsTable}.branch_id")
            ->whereColumn('report_branch.asab_company_id', "{$operationsTable}.company_id")
            ->whereColumn('report_invoice.supplier_id', DB::raw($supplierExpression))
            ->whereRaw($invoiceIdLinkExpression)
            ->whereNull('report_order.deleted_at')
            ->whereNull('report_invoice.deleted_at')
            ->selectRaw("{$supplierExpression} AS supplier_id")
            ->selectRaw('COUNT(DISTINCT report_invoice.id) AS invoice_count')
            ->groupByRaw($supplierExpression)
            ->get();

        foreach ($approvedInvoiceCounts as $row) {
            $sid = (string) $row->supplier_id;
            if (isset($agg[$sid])) {
                $agg[$sid]['invoiceCount'] = (int) $row->invoice_count;
            }
        }

        $returnOperations = (clone $this->scope($from, $to, $branchIds))
            ->where('module_key', 'purchases')
            ->where('source_module', 'purchase_return')
            ->where('status', Operation::STATUS_FINAL)
            ->whereNotNull('source_id')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['source_id', 'company_id', 'branch_id', 'amount'])
            ->unique('source_id');

        if ($returnOperations->isNotEmpty()) {
            $returnOrders = ReturnOrder::query()
                ->whereIn('id', $returnOperations->pluck('source_id')->all())
                ->get(['id', 'supplier_id', 'branch_id', 'financial_status'])
                ->keyBy('id');
            $branchCompanies = Branch::query()
                ->whereIn('id', $returnOperations->pluck('branch_id')->unique()->all())
                ->pluck('asab_company_id', 'id');

            foreach ($returnOperations as $operation) {
                $return = $returnOrders->get((string) $operation->source_id);
                if (! $return
                    || (string) $return->branch_id !== (string) $operation->branch_id
                    || (string) ($branchCompanies[$return->branch_id] ?? '') !== (string) $operation->company_id
                    || $return->financial_status !== 'approved_by_head'
                    || ! $return->supplier_id) {
                    continue;
                }

                $sid = (string) $return->supplier_id;
                $agg[$sid] ??= [
                    'supplierId' => $sid,
                    'invoiceCount' => 0,
                    'netValueOfApprovedInvoicesHalalas' => 0,
                    'pendingOrderCount' => 0,
                    'pendingOrderValueHalalas' => 0,
                    'awaitingFinalApprovalOrderCount' => 0,
                    'awaitingFinalApprovalOrderValueHalalas' => 0,
                    'rejectedOrderCount' => 0,
                    'rejectedOrderValueHalalas' => 0,
                ];
                $agg[$sid]['netValueOfApprovedInvoicesHalalas'] += (int) $operation->amount;
            }
        }

        $supplierIds = array_keys($agg);
        $supplierRecords = $supplierIds === [] ? collect() : AsabSupplier::query()
            ->where(fn ($query) => $query->whereIn('id', $supplierIds)->orWhereIn('legacy_supplier_id', $supplierIds))
            ->get(['id', 'legacy_supplier_id', 'name']);
        $names = [];
        foreach ($supplierRecords as $supplier) {
            if (in_array((string) $supplier->id, $supplierIds, true)) {
                $names[(string) $supplier->id] = $supplier->name;
            }
        }
        foreach ($supplierRecords as $supplier) {
            if ($supplier->legacy_supplier_id && in_array((string) $supplier->legacy_supplier_id, $supplierIds, true)) {
                $names[(string) $supplier->legacy_supplier_id] ??= $supplier->name;
            }
        }

        $suppliers = array_map(function ($row) use ($names) {
            $row['supplierName'] = $names[$row['supplierId']] ?? null;
            $row['totalHalalas'] = $row['netValueOfApprovedInvoicesHalalas']; // compatibility alias; now uses the approved-invoice definition

            return $row;
        }, array_values($agg));
        usort($suppliers, fn ($a, $b) => $b['netValueOfApprovedInvoicesHalalas'] <=> $a['netValueOfApprovedInvoicesHalalas']);

        return ['metricName' => 'Net Value of Approved Invoices', 'suppliers' => $suppliers];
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
