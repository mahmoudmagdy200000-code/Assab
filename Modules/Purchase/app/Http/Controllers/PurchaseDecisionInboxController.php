<?php

namespace Modules\Purchase\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Http\Controllers\AsabController;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Services\MobileBranchScopeService;
use Modules\Branch\Models\Branch;
use Modules\BrandOwner\Models\BrandOwner;
use Modules\Purchase\Enums\OrderType;
use Modules\Purchase\Enums\ReturnRequiredAction;
use Modules\Purchase\Enums\ReturnStatus;
use Modules\Purchase\Models\GoodsReceipt;
use Modules\Purchase\Models\ReturnOrder;
use Modules\Purchase\Services\PurchaseAuthorizationService;
use Modules\Purchase\Services\PurchaseTolerancePolicy;

class PurchaseDecisionInboxController extends AsabController
{
    public function index(Request $request, PurchaseTolerancePolicy $policy): JsonResponse
    {
        return $this->run(function () use ($request, $policy) {
            $data = $request->validate([
                'kind' => 'required|in:receipts,returns',
                'page' => 'sometimes|integer|min:1',
            ]);
            $actor = $request->user();
            $candidates = match (true) {
                $actor instanceof AsabUser && $actor->company_id !== null => Branch::where('asab_company_id', $actor->company_id),
                $actor instanceof BrandOwner => Branch::whereIn('id', app(MobileBranchScopeService::class)->visibleBranchIds($actor)),
                default => Branch::whereIn('id', app(PurchaseAuthorizationService::class)->resolveActingBranchIds($actor)),
            };
            $branchIds = $candidates->get()->filter(function (Branch $branch) use ($policy, $actor) {
                try {
                    $policy->actor($actor, $branch);

                    return true;
                } catch (AsabException) {
                    return false;
                }
            })->modelKeys();

            $directOrder = fn ($query) => $query->where('order_type', OrderType::DIRECT_SUPPLIER);
            if ($data['kind'] === 'receipts') {
                $rows = GoodsReceipt::whereIn('branch_id', $branchIds)->whereHas('purchaseOrder', $directOrder)
                    ->where('status', '!=', 'draft')
                    ->where(fn ($query) => $query->whereHas('items', fn ($items) => $items->where('quantity_excess_reserved', '>', 0))
                        ->orWhereNotNull('cost_adjustment_meta->pending_price_deltas')
                        ->orWhereNull('cost_adjustment_meta->invoice_line_prices')
                        ->orWhereDoesntHave('invoice'))
                    ->latest('created_at')->orderByDesc('id')->paginate(20);
                $results = $rows->map(fn (GoodsReceipt $receipt) => ['id' => $receipt->id, 'number' => $receipt->receipt_number]);
            } else {
                $rows = ReturnOrder::whereIn('branch_id', $branchIds)->whereHas('purchaseOrder', $directOrder)
                    ->whereIn('status', [ReturnStatus::APPROVED, ReturnStatus::RESOLVED, ReturnStatus::CLOSED])
                    ->whereIn('required_action', [ReturnRequiredAction::CASH_REFUND, ReturnRequiredAction::CREDIT_FUTURE_ORDER])
                    ->where('financial_status', 'pending_review')
                    ->latest('created_at')->orderByDesc('id')->paginate(20);
                $results = $rows->map(fn (ReturnOrder $return) => ['id' => $return->id, 'number' => $return->return_number]);
            }

            return $this->ok(['rows' => $results, 'page' => $rows->currentPage(), 'last_page' => $rows->lastPage()]);
        });
    }
}
