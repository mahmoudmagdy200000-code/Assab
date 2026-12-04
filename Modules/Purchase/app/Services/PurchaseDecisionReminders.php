<?php

namespace Modules\Purchase\Services;

use Illuminate\Support\Facades\DB;
use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Models\AsabNotification;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Services\NotificationService;
use Modules\Branch\Models\Branch;
use Modules\Purchase\Enums\OrderType;
use Modules\Purchase\Enums\ReturnStatus;
use Modules\Purchase\Models\GoodsReceipt;
use Modules\Purchase\Models\ReturnOrder;

class PurchaseDecisionReminders
{
    public function __construct(
        private readonly PurchaseTolerancePolicy $policy,
        private readonly DirectPurchaseReceiptService $receipts,
        private readonly DirectPurchaseReturnService $returns,
        private readonly NotificationService $notifications,
    ) {}

    public function generate(string $companyId): int
    {
        $branchIds = Branch::where('asab_company_id', $companyId)->pluck('id');
        $candidates = AsabUser::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'active')
            ->whereHas('roleAssignments', fn ($query) => $query->whereIn('role_key',
                ['branch-manager', 'branch_manager', 'branch', 'brand-owner', 'brand-manager']))
            ->get();

        $sent = 0;
        $directOrder = fn ($query) => $query->where('order_type', OrderType::DIRECT_SUPPLIER);
        $overdue = now()->subDay();

        GoodsReceipt::whereIn('branch_id', $branchIds)->whereHas('purchaseOrder', $directOrder)
            ->where('updated_at', '<=', $overdue)
            ->where(fn ($query) => $query->whereHas('items', fn ($items) => $items->where('quantity_excess_reserved', '>', 0))
                ->orWhereNotNull('cost_adjustment_meta->pending_price_deltas'))
            ->chunkById(100, function ($receipts) use ($candidates, &$sent) {
                foreach ($receipts as $receipt) {
                    $sent += DB::transaction(function () use ($receipt, $candidates) {
                        $receipt = $this->receipts->lockReceipt($receipt->id);
                        $branch = $receipt->purchaseOrder?->branch;
                        if (! $branch || $branch->id !== $receipt->branch_id) {
                            return 0;
                        }
                        $roles = [];
                        foreach ($this->receipts->quantityReview($receipt)['lines'] as $assessment) {
                            $roles = array_merge($roles, $assessment['required_roles'] ?? ['branch-manager']);
                        }
                        foreach ($receipt->cost_adjustment_meta['pending_price_deltas'] ?? [] as $delta) {
                            $line = $receipt->items->find($delta['receipt_item_id']);
                            if ($line && (float) $line->quantity_excess_reserved <= 0) {
                                $assessment = $this->receipts->assessment($receipt, $line, includeReserved: false);
                                $roles = array_merge($roles, $assessment['required_roles'] ?? ['branch-manager']);
                            }
                        }

                        return $this->notify($branch, $candidates, $roles, 'goods_receipt', $receipt->id, $receipt->receipt_number);
                    });
                }
            });

        ReturnOrder::whereIn('branch_id', $branchIds)->whereHas('purchaseOrder', $directOrder)
            ->whereIn('status', [ReturnStatus::APPROVED, ReturnStatus::RESOLVED, ReturnStatus::CLOSED])
            ->where('financial_status', 'pending_review')->where('updated_at', '<=', $overdue)
            ->chunkById(100, function ($returns) use ($candidates, &$sent) {
                foreach ($returns as $return) {
                    $sent += DB::transaction(function () use ($return, $candidates) {
                        $return = $this->returns->lockReturn($return->id);
                        $branch = $return->purchaseOrder?->branch;
                        if (! $branch || $branch->id !== $return->branch_id || ! $this->returns->supports($return)) {
                            return 0;
                        }

                        return $this->notify($branch, $candidates, $this->returns->pendingRoles($return), 'purchase_return', $return->id, $return->return_number);
                    });
                }
            });

        return $sent;
    }

    private function notify(Branch $branch, iterable $candidates, array $roles, string $type, string $id, string $number): int
    {
        if ($roles === []) {
            return 0;
        }
        $sent = 0;
        foreach ($candidates as $user) {
            try {
                $actor = $this->policy->actor($user, $branch);
            } catch (AsabException) {
                continue;
            }
            if (array_intersect($actor['roles'], $roles) === [] || AsabNotification::where('user_id', $user->id)
                ->where('type', 'purchase.variance_pending')->where('ref_type', $type)->where('ref_id', $id)
                ->where('created_at', '>=', now()->subDay())->exists()) {
                continue;
            }

            $this->notifications->push($user->id, 'purchase.variance_pending', 'فرق مشتريات بانتظار المراجعة', $number,
                null, ['type' => $type, 'id' => $id]);
            $sent++;
        }

        return $sent;
    }
}
