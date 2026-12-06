<?php

namespace Modules\Admin\Services;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Modules\Admin\Models\Operation;
use Modules\Admin\Support\TenantContext;
use Modules\Purchase\Enums\OrderType;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Services\DirectPurchaseReceiptService;
use Modules\Purchase\Services\ReceiptPriceApprovalService;

/**
 * T06.3 — hydrate the received-quantity leg of the 3-way match from the legacy
 * mobile world. Real `quantity_received` lives only in `purchase_order_items`
 * (fallback `goods_receipt_items`); ASAB operations never captured it.
 *
 * A purchases op links a legacy PO by `source_module='purchase'` + `source_id`,
 * or by `payload.legacyOrderId`. The link is tenant-guarded: the legacy PO's
 * branch must be inside the caller's legacy branch scope, so one company can
 * never read another's receipts. Ops with no legacy link keep `rcvQty=null`
 * (the match then reads `pending`, computed from ordered qty alone).
 */
class PurchaseReceivingBridge
{
    public function __construct(private readonly TenantBranchResolver $branches) {}

    /**
     * rowId → received quantity for a purchases op, or null when it has no
     * (in-scope) legacy link.
     *
     * @return array<string, float>|null
     */
    public function receivedByRow(Operation $op): ?array
    {
        $legacyId = $op->source_module === 'purchase' ? $op->source_id : ($op->payload['legacyOrderId'] ?? null);
        if ($legacyId === null || ! class_exists(\Modules\Purchase\Models\PurchaseOrder::class)) {
            return null;
        }

        $order = \Modules\Purchase\Models\PurchaseOrder::query()
            ->with('items:id,purchase_order_id,item_id,quantity_received')
            ->find($legacyId, ['id', 'branch_id']);
        if ($order === null || ! $this->branchInScope($order->branch_id)) {
            return null;
        }

        $received = [];
        foreach ($order->items as $item) {
            if ($item->quantity_received === null) {
                continue;
            }
            // The canonical payload's rowId IS the legacy order-item id, so key
            // by both: matching on item_id alone left every bridged line
            // «بانتظار الاستلام» because no rowId ever equalled an item_id.
            $received[(string) $item->id] = (float) $item->quantity_received;
            if ($item->item_id !== null) {
                $received[(string) $item->item_id] = (float) $item->quantity_received;
            }
        }

        return $received;
    }

    /**
     * Batch counterpart for list surfaces: operationId → (rowId → received qty).
     * Two queries for the whole page instead of two per operation.
     *
     * @param  Operation[]  $ops
     * @return array<string, array<string, float>>
     */
    public function receivedByRowForMany(array $ops): array
    {
        if ($ops === [] || ! class_exists(\Modules\Purchase\Models\PurchaseOrder::class)) {
            return [];
        }

        $legacyByOp = [];
        foreach ($ops as $op) {
            $legacyId = $op->source_module === 'purchase' ? $op->source_id : ($op->payload['legacyOrderId'] ?? null);
            if ($legacyId !== null) {
                $legacyByOp[$op->id] = (string) $legacyId;
            }
        }
        if ($legacyByOp === []) {
            return [];
        }

        $orders = \Modules\Purchase\Models\PurchaseOrder::query()
            ->with('items:id,purchase_order_id,item_id,quantity_received')
            ->whereIn('id', array_values(array_unique($legacyByOp)))
            ->get(['id', 'branch_id'])
            ->keyBy('id');

        $out = [];
        foreach ($legacyByOp as $opId => $legacyId) {
            $order = $orders->get($legacyId);
            if ($order === null || ! $this->branchInScope($order->branch_id)) {
                continue;
            }

            $received = [];
            foreach ($order->items as $item) {
                if ($item->quantity_received === null) {
                    continue;
                }
                // Keyed BOTH ways: the canonical payload's rowId is the legacy
                // order-item id, older payloads key their rows by item_id.
                $received[(string) $item->id] = (float) $item->quantity_received;
                if ($item->item_id !== null) {
                    $received[(string) $item->item_id] = (float) $item->quantity_received;
                }
            }
            if ($received !== []) {
                $out[$opId] = $received;
            }
        }

        return $out;
    }

    /**
     * Final-approved direct invoice line values keyed by operation ID and PO line ID.
     * These values are read from the receipt evidence sealed into the final
     * financial review. The PO and operation payloads remain untouched.
     *
     * @param  Operation[]  $ops
     * @return array<string, array<string, array{unitPriceHalalas:?int,totalHalalas:int,segments:array<int, array{unitPriceHalalas:int,qty:float,totalHalalas:int}>}>>
     */
    public function finalApprovedInvoiceLinesForMany(array $ops): array
    {
        $orderByOperation = [];
        foreach ($ops as $op) {
            if ($op->source_module === 'purchase'
                && $op->source_id !== null
                && $op->status === Operation::STATUS_FINAL
                && $op->final_approved_at !== null
                && is_array($op->payload['purchaseFinancialReview']['evidence'] ?? null)) {
                $orderByOperation[$op->id] = (string) $op->source_id;
            }
        }
        if ($orderByOperation === []) {
            return [];
        }

        $orders = PurchaseOrder::query()
            ->with(['branch', 'items', 'goodsReceipts.items', 'goodsReceipts.invoice'])
            ->whereIn('id', array_values(array_unique($orderByOperation)))
            ->get()
            ->keyBy('id');

        $directReceipts = app(DirectPurchaseReceiptService::class);
        $priceApprovals = app(ReceiptPriceApprovalService::class);
        $out = [];

        foreach ($ops as $op) {
            $orderId = $orderByOperation[$op->id] ?? null;
            $order = $orderId !== null ? $orders->get($orderId) : null;
            if ($order === null
                || $order->order_type !== OrderType::DIRECT_SUPPLIER
                || (string) $order->branch_id !== (string) $op->branch_id
                || (string) $order->branch?->asab_company_id !== (string) $op->company_id
                || ! $this->branchInScope($order->branch_id)) {
                continue;
            }

            $evidenceByReceipt = collect($op->payload['purchaseFinancialReview']['evidence'])
                ->filter(fn ($entry) => is_array($entry) && isset($entry['receiptId'], $entry['invoiceId']))
                ->keyBy(fn ($entry) => (string) $entry['receiptId']);
            $poItems = $order->items->keyBy(fn ($item) => (string) $item->id);
            $candidates = [];
            $ambiguousLines = [];
            $hasPriceChange = [];

            foreach ($order->goodsReceipts as $receipt) {
                $evidence = $evidenceByReceipt->get((string) $receipt->id);
                $invoice = $receipt->invoice;
                if ($evidence === null || $invoice === null
                    || (string) $invoice->id !== (string) $evidence['invoiceId']
                    || (int) ($receipt->cost_adjustment_meta['invoice_price_revision'] ?? 0)
                        !== (int) ($evidence['invoiceRevision'] ?? -1)) {
                    foreach ($receipt->items as $receiptItem) {
                        $poItemId = (string) $receiptItem->purchase_order_item_id;
                        if ($poItems->has($poItemId)) {
                            $ambiguousLines[$poItemId] = true;
                            unset($candidates[$poItemId]);
                        }
                    }

                    continue;
                }

                $authorizedLineIds = array_fill_keys(
                    array_map('strval', $priceApprovals->authorizedLines($receipt, $invoice)),
                    true,
                );
                $approvedTargets = $priceApprovals->previousApprovedTargets($receipt, $invoice);
                $snapshotDecisionIds = is_array($evidence['priceDecisionIds'] ?? null)
                    ? $evidence['priceDecisionIds'] : [];

                foreach ($receipt->items as $receiptItem) {
                    $poItemId = (string) $receiptItem->purchase_order_item_id;
                    $poItem = $poItems->get($poItemId);
                    if ($poItem === null || $receiptItem->is_unlisted || (float) $receiptItem->quantity_available_posted <= 0) {
                        continue;
                    }

                    $invoicePrice = $directReceipts->priceFor($receipt, $receiptItem)
                        ?? BigDecimal::of((string) $poItem->unit_price);
                    $unitPriceHalalas = $invoicePrice->withPointMovedRight(2)
                        ->toScale(0, RoundingMode::HALF_UP)->toInt();
                    $qty = (float) $receiptItem->quantity_available_posted;

                    if ($invoicePrice->isEqualTo((string) $poItem->unit_price)) {
                        $lineTotalHalalas = BigDecimal::of((string) $poItem->unit_price)
                            ->multipliedBy((string) $receiptItem->quantity_available_posted)
                            ->withPointMovedRight(2)
                            ->toScale(0, RoundingMode::HALF_UP)
                            ->toInt();
                    } else {
                        if (empty($authorizedLineIds[$receiptItem->id])) {
                            $ambiguousLines[$poItemId] = true;
                            unset($candidates[$poItemId]);

                            continue;
                        }

                        $decisionId = $receipt->cost_adjustment_meta['price_approval_ids'][$receiptItem->id] ?? null;
                        $snapshotDecisionId = $snapshotDecisionIds[$receiptItem->id] ?? null;
                        if ($decisionId === null || (string) $decisionId !== (string) $snapshotDecisionId) {
                            $ambiguousLines[$poItemId] = true;
                            unset($candidates[$poItemId]);

                            continue;
                        }

                        $approvedTotal = $approvedTargets[$receiptItem->id] ?? null;
                        if (! is_numeric($approvedTotal)) {
                            $ambiguousLines[$poItemId] = true;
                            unset($candidates[$poItemId]);

                            continue;
                        }

                        $lineTotalHalalas = (int) $approvedTotal;
                        $hasPriceChange[$poItemId] = true;
                    }

                    if (! isset($candidates[$poItemId])) {
                        $candidates[$poItemId] = [
                            'totalHalalas' => 0,
                            'segments' => [],
                        ];
                    }

                    $candidates[$poItemId]['totalHalalas'] += $lineTotalHalalas;
                    if (isset($candidates[$poItemId]['segments'][$unitPriceHalalas])) {
                        $candidates[$poItemId]['segments'][$unitPriceHalalas]['qty'] += $qty;
                        $candidates[$poItemId]['segments'][$unitPriceHalalas]['totalHalalas'] += $lineTotalHalalas;
                    } else {
                        $candidates[$poItemId]['segments'][$unitPriceHalalas] = [
                            'unitPriceHalalas' => $unitPriceHalalas,
                            'qty' => $qty,
                            'totalHalalas' => $lineTotalHalalas,
                        ];
                    }
                }
            }

            foreach ($candidates as $poItemId => $candidate) {
                if (isset($ambiguousLines[$poItemId]) || empty($hasPriceChange[$poItemId])) {
                    continue;
                }

                $segments = array_values($candidate['segments']);
                $out[$op->id][$poItemId] = [
                    'unitPriceHalalas' => count($segments) === 1 ? $segments[0]['unitPriceHalalas'] : null,
                    'totalHalalas' => $candidate['totalHalalas'],
                    'segments' => $segments,
                ];
            }
        }

        return $out;
    }

    /** The legacy PO's branch must be inside the caller's legacy branch scope. */
    private function branchInScope(?string $branchId): bool
    {
        $allowed = $this->branches->legacyBranchIds(app(TenantContext::class));

        // null = platform admin (unrestricted). A scoped caller with a null
        // branch on the legacy order fails closed.
        if ($allowed === null) {
            return true;
        }

        return $branchId !== null && in_array($branchId, $allowed, true);
    }
}
