<?php

namespace Modules\Purchase\Services;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\Operation;
use Modules\Admin\Services\PurchaseOrderBridgeService;
use Modules\Purchase\Enums\OrderType;
use Modules\Purchase\Models\GoodsReceipt;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Models\PurchaseVariance;

class DirectPurchaseFinancialReview
{
    public function lockOrder(Operation $operation): ?PurchaseOrder
    {
        if ($operation->source_module !== PurchaseOrderBridgeService::SOURCE) {
            return null;
        }

        return PurchaseOrder::withoutGlobalScopes()->with('branch')
            ->whereKey($operation->source_id)->where('order_type', OrderType::DIRECT_SUPPLIER)
            ->lockForUpdate()->first();
    }

    public function assertReceiptEditable(GoodsReceipt $receipt): void
    {
        $order = $receipt->purchaseOrder;
        if ($order?->order_type === OrderType::DIRECT_SUPPLIER) {
            $this->assertOrderEditable($order);
        }
    }

    public function assertOrderEditable(PurchaseOrder $order): void
    {
        if ($order->order_type !== OrderType::DIRECT_SUPPLIER) {
            return;
        }
        $settled = Operation::withoutGlobalScopes()
            ->where('source_module', PurchaseOrderBridgeService::SOURCE)
            ->where('source_id', $order->id)->whereNull('deleted_at')
            ->whereIn('status', [Operation::STATUS_APPROVED, Operation::STATUS_FINAL])->exists();

        if ($settled) {
            throw new AsabException('PURCHASE_FINANCIAL_REVIEW_LOCKED', 'Return this purchase for financial review before changing the receipt evidence.', status: 409);
        }
    }

    public function snapshot(PurchaseOrder $order, Operation $operation, AsabUser $actor, bool $final): array
    {
        if ($order->branch_id !== $operation->branch_id || $order->branch?->asab_company_id !== $operation->company_id
            || ! $actor->hasAnyAsabRole([$final ? 'head' : 'accountant'])
            || ($final && $actor->id === $operation->approved_by_id)) {
            throw new AsabException('PURCHASE_FINANCIAL_ROLE_REQUIRED', 'An assigned accountant and a different head accountant must review this purchase in order.', status: 403);
        }

        $receipts = GoodsReceipt::with(['items', 'invoice'])->where('purchase_order_id', $order->id)->orderBy('id')->get();
        if ($receipts->isEmpty() || PurchaseVariance::where('purchase_order_id', $order->id)
            ->whereNotIn('status', ['resolved', 'closed'])->exists()) {
            throw $this->pending();
        }

        $net = BigDecimal::zero();
        $tax = BigDecimal::zero();
        $payable = BigDecimal::zero();
        $evidence = [];
        $receiptDecisions = app(DirectPurchaseReceiptService::class);
        $priceApprovals = app(ReceiptPriceApprovalService::class);
        foreach ($receipts as $receipt) {
            $invoice = $receipt->invoice;
            $meta = $receipt->cost_adjustment_meta ?? [];
            $hasReserved = $receipt->items->contains(fn ($line) => (float) $line->quantity_excess_reserved > 0);
            if (! $invoice || $hasReserved || ! empty($meta['pending_price_deltas'])
                || ! empty($meta['awaiting_corrected_document'])) {
                throw $this->pending();
            }
            $authorized = $priceApprovals->authorizedLines($receipt, $invoice);
            $receivedTaxableBase = BigDecimal::zero();
            foreach ($receipt->items as $line) {
                if ($line->is_unlisted || (float) $line->quantity_available_posted <= 0) {
                    continue;
                }
                $price = $receiptDecisions->priceFor($receipt, $line) ?? BigDecimal::of($line->unit_price);
                if (! $price->isEqualTo($line->unit_price) && ! in_array($line->id, $authorized, true)) {
                    throw $this->pending();
                }
                $receivedTaxableBase = $receivedTaxableBase->plus($price->multipliedBy($line->quantity_available_posted));
            }
            if (! $receivedTaxableBase->toScale(2, RoundingMode::HALF_UP)->isEqualTo($invoice->amount_before_tax)) {
                throw $this->pending();
            }

            $net = $net->plus($invoice->amount_before_tax);
            $tax = $tax->plus($invoice->tax_amount);
            $payable = $payable->plus($invoice->final_amount ?? $invoice->total_amount);
            $evidence[] = [
                'receiptId' => $receipt->id,
                'invoiceId' => $invoice->id,
                'invoiceRevision' => $meta['invoice_price_revision'] ?? 0,
                'priceDecisionIds' => $meta['price_approval_ids'] ?? [],
            ];
        }
        $halalas = fn (BigDecimal $amount) => $amount->withPointMovedRight(2)->toScale(0, RoundingMode::HALF_UP)->toInt();

        return [
            'evidence' => $evidence,
            'netHalalas' => $halalas($net),
            'taxHalalas' => $halalas($tax),
            'payableHalalas' => $halalas($payable),
        ];
    }

    private function pending(): AsabException
    {
        return new AsabException('PURCHASE_OPERATIONAL_REVIEW_REQUIRED', 'Record the supplier invoice and resolve the receipt differences before financial approval.', status: 409);
    }
}
