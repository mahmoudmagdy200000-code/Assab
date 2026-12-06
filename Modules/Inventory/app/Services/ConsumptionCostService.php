<?php

namespace Modules\Inventory\Services;

use Illuminate\Support\Carbon;
use Modules\Inventory\Models\ConsumptionDailyCoverage;
use Modules\Inventory\Models\InventoryMonthlyCost;

/** Values confirmed, complete imported consumption at approved monthly costs. */
class ConsumptionCostService
{
    /**
     * @param  array<array{companyId:string,branchId:string}>  $scopePairs
     * @return array{amount:?int,status:string,reason:?string}
     */
    public function calculate(array $scopePairs, string $from, string $to): array
    {
        $fromDate = Carbon::parse($from)->toDateString();
        $toDate = Carbon::parse($to)->toDateString();
        if ($fromDate > $toDate) {
            return ['amount' => null, 'status' => 'unavailable', 'reason' => 'بداية الفترة بعد نهايتها'];
        }
        if ($scopePairs === []) {
            return ['amount' => null, 'status' => 'unavailable', 'reason' => 'لا توجد فروع مطابقة للنطاق'];
        }
        $expectedDays = (int) Carbon::parse($fromDate)->diffInDays(Carbon::parse($toDate)) + 1;
        $total = 0;

        foreach ($scopePairs as $scope) {
            $coverages = ConsumptionDailyCoverage::with('lines')
                ->where('company_id', $scope['companyId'])
                ->where('branch_id', $scope['branchId'])
                ->whereBetween('business_date', [$fromDate, $toDate])
                ->where('status', 'CONFIRMED')
                ->get();

            if ($coverages->count() !== $expectedDays
                || $coverages->contains(fn ($coverage) => $coverage->day_status !== 'COMPLETE')) {
                return ['amount' => null, 'status' => 'unavailable', 'reason' => 'تغطية الاستهلاك المؤكد غير مكتملة للفترة'];
            }

            $monthlyCosts = InventoryMonthlyCost::query()
                ->where('company_id', $scope['companyId'])
                ->where('branch_id', $scope['branchId'])
                ->whereBetween('year_month', [Carbon::parse($fromDate)->format('Y-m'), Carbon::parse($toDate)->format('Y-m')])
                ->where('status', InventoryMonthlyCost::STATUS_APPROVED)
                ->get()
                ->keyBy(fn ($cost) => $cost->item_id.'|'.$cost->year_month);

            foreach ($coverages as $coverage) {
                $yearMonth = Carbon::parse($coverage->business_date)->format('Y-m');
                foreach ($coverage->lines as $line) {
                    $quantity = (float) $line->normal_consumed_qty;
                    if ($quantity <= 0) {
                        continue;
                    }

                    $cost = $monthlyCosts->get($line->item_id.'|'.$yearMonth);
                    if (! $cost) {
                        return ['amount' => null, 'status' => 'unavailable', 'reason' => 'التكلفة الشهرية المعتمدة غير متاحة'];
                    }
                    $total += (int) round($quantity * (int) $cost->unit_cost_halalas);
                }
            }
        }

        return ['amount' => $total, 'status' => 'available', 'reason' => null];
    }
}
