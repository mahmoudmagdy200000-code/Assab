<?php

namespace Modules\Purchase\Services;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Models\AsabUser;
use Modules\Purchase\Enums\OrderItemStatus;
use Modules\Purchase\Enums\OrderType;
use Modules\Purchase\Enums\TimelineEventType;
use Modules\Purchase\Models\GoodsReceipt;
use Modules\Purchase\Models\GoodsReceiptItem;
use Modules\Purchase\Models\OrderTimeline;
use Modules\Purchase\Models\PurchaseInvoice;
use Modules\Purchase\Models\PurchaseOrder;

class DirectPurchaseReceiptService
{
    public function __construct(private readonly PurchaseTolerancePolicy $policy) {}

    public function lockReceipt(string $receiptId): GoodsReceipt
    {
        // Lock the original order before calculating cumulative purchase tolerances.
        // Standard and direct partial receipts must serialize against the same source
        // line; otherwise two concurrent receipts can each pass against an old total.
        $order = PurchaseOrder::withoutGlobalScopes()
            ->whereIn('id', GoodsReceipt::whereKey($receiptId)->select('purchase_order_id'))
            ->lockForUpdate()->first();

        $receipt = GoodsReceipt::whereKey($receiptId)->lockForUpdate()->firstOrFail();
        if ($order) {
            $receipt->setRelation('purchaseOrder', $order->load('branch'));
            $receipt->setRelation('items', $receipt->items()->lockForUpdate()->get());
        } else {
            $receipt->load(['purchaseOrder.branch', 'items']);
        }

        return $receipt;
    }

    public function supports(GoodsReceipt $receipt): bool
    {
        return $receipt->purchaseOrder?->order_type === OrderType::DIRECT_SUPPLIER;
    }

    public function actor(mixed $user, GoodsReceipt $receipt): array
    {
        $branch = $receipt->purchaseOrder?->branch;
        if (! $this->supports($receipt) || ! $branch || $branch->id !== $receipt->branch_id) {
            throw new AsabException('PURCHASE_VARIANCE_UNSUPPORTED', 'This receipt cannot enter direct purchase review.', status: 403);
        }

        return $this->policy->actor($user, $branch);
    }

    /** Verify supplier invoice evidence against receipt quantities and the original order lines. */
    public function invoiceLinePrices(GoodsReceipt $receipt, array $evidence): array
    {
        $lines = $this->billableItems($receipt);
        $prices = [];
        foreach ($evidence as $entry) {
            $line = $lines->firstWhere('purchase_order_item_id', $entry['purchase_order_item_id']);
            if (! $line || isset($prices[$line->id])) {
                throw new \InvalidArgumentException('Each invoice line must match one unique source line received on this receipt.');
            }
            $price = BigDecimal::of($entry['unit_price']);
            if ($price->isNegative()) {
                throw new \InvalidArgumentException('Invoice unit prices cannot be negative.');
            }
            $prices[$line->id] = (string) $price->stripTrailingZeros();
        }
        if (count($prices) !== $lines->count()) {
            throw new \InvalidArgumentException('Invoice evidence must include every billable line on the receipt.');
        }
        ksort($prices);

        return $prices;
    }

    public function invoiceTaxableBase(GoodsReceipt $receipt, array $prices): BigDecimal
    {
        return $this->billableItems($receipt)->reduce(
            fn (BigDecimal $total, GoodsReceiptItem $line) => $total->plus(
                BigDecimal::of($prices[$line->id])->multipliedBy($this->billableQuantity($line))
            ),
            BigDecimal::zero(),
        );
    }

    private function billableItems(GoodsReceipt $receipt): Collection
    {
        return $receipt->items->filter(fn (GoodsReceiptItem $line) => ! $line->is_unlisted
            && $line->purchase_order_item_id !== null && $this->billableQuantity($line)->isPositive());
    }

    public function invoiceLineQuantities(GoodsReceipt $receipt): array
    {
        $quantities = $this->billableItems($receipt)->mapWithKeys(fn ($line) => [$line->id => (string) $this->billableQuantity($line)])->all();
        ksort($quantities);

        return $quantities;
    }

    private function billableQuantity(GoodsReceiptItem $line): BigDecimal
    {
        return BigDecimal::of($line->excess_status === 'rejected' ? $line->quantity_available_posted : $line->quantity_received);
    }

    public function priceFor(GoodsReceipt $receipt, GoodsReceiptItem $line): ?BigDecimal
    {
        $price = $receipt->cost_adjustment_meta['invoice_line_prices'][$line->id] ?? null;
        $quantity = $receipt->cost_adjustment_meta['invoice_line_quantities'][$line->id] ?? null;

        return $price !== null && $quantity !== null && $this->billableQuantity($line)->isEqualTo($quantity)
            ? BigDecimal::of($price) : null;
    }

    /** Positive unit-price increases cannot be offset by a shortage or another line's discount. */
    public function assessment(GoodsReceipt $receipt, GoodsReceiptItem $line, bool $includeReserved): ?array
    {
        $order = $receipt->purchaseOrder;
        $source = $order->items()->whereKey($line->purchase_order_item_id)->lockForUpdate()->first();
        if (! $source || $source->item_id !== $line->item_id
            || $source->status->isCancelled() || $source->status === OrderItemStatus::REJECTED) {
            return null;
        }

        $unitPrice = BigDecimal::of($source->unit_price);
        $approvedQuantity = BigDecimal::of($source->quantity_confirmed ?? $source->quantity_ordered);
        if (! $approvedQuantity->isPositive()) {
            return null;
        }

        $committedQuantity = BigDecimal::zero();
        $priceIncrease = BigDecimal::zero();
        $lineEvidence = [];
        $receivedLines = GoodsReceiptItem::with('goodsReceipt.invoice')
            ->where('purchase_order_item_id', $source->id)
            ->whereHas('goodsReceipt', fn ($q) => $q->where('purchase_order_id', $order->id))
            ->orderBy('id')->get();

        foreach ($receivedLines as $received) {
            $document = $received->goodsReceipt;
            $quantity = BigDecimal::of($received->quantity_available_posted ?? $received->quantity_received);
            if ($includeReserved && $received->id === $line->id) {
                $quantity = $quantity->plus($received->quantity_excess_reserved ?? 0);
            }
            if (! $quantity->isPositive()) {
                continue;
            }
            $price = $this->priceFor($document, $received);
            if ($document->invoice && $price === null) {
                // The aggregate can conceal offsetting prices on individual invoice lines.
                return null;
            }
            $price ??= $unitPrice;
            $committedQuantity = $committedQuantity->plus($quantity);
            $increase = $price->minus($unitPrice)->multipliedBy($quantity);
            if ($document->invoice) {
                $postedTargets = app(ReceiptPriceApprovalService::class)->previousApprovedTargets($document, $document->invoice);
                if (isset($postedTargets[$received->id])) {
                    $postedCost = BigDecimal::of($postedTargets[$received->id])->withPointMovedLeft(2);
                    $increase = BigDecimal::max($increase, $postedCost->minus($unitPrice->multipliedBy($received->quantity_available_posted)));
                }
            }
            $priceIncrease = $priceIncrease->plus(BigDecimal::max(0, $increase));
            $lineEvidence[] = [$received->id, (string) $quantity, (string) $price,
                $document->cost_adjustment_meta['invoice_price_revision'] ?? 0];
        }

        $quantityIncrease = BigDecimal::max(0, $committedQuantity->minus($approvedQuantity))->multipliedBy($unitPrice);
        $comparison = $this->policy->compare(
            $this->policy->settings((string) $order->branch->asab_company_id, lock: true),
            $this->policy->approvedLineValue($source),
            $quantityIncrease->plus($priceIncrease),
        );

        return $comparison + [
            'purchase_order_item_id' => $source->id,
            'receipt_item_id' => $line->id,
            'approved_quantity' => (string) $approvedQuantity,
            'approved_unit_price' => (string) $unitPrice,
            'cumulative_quantity' => (string) $committedQuantity,
            'evidence' => $lineEvidence,
        ];
    }

    public function decide(array $actor, ?array $assessment): array
    {
        if ($assessment === null) {
            throw new AsabException('PURCHASE_LINE_EVIDENCE_REQUIRED', 'The approved order line or matching supplier invoice lines must be available before deciding.', status: 409);
        }

        return $assessment + ['actor_role' => $this->policy->assertMayDecide($actor, $assessment)];
    }

    public function quantityReview(GoodsReceipt $receipt): array
    {
        $lines = [];
        foreach ($receipt->items->sortBy('id') as $line) {
            if ((float) $line->quantity_excess_reserved > 0 && $line->excess_status === 'reserved_pending_approval') {
                $lines[$line->id] = $this->assessment($receipt, $line, includeReserved: true);
            }
        }

        return ['lines' => $lines, 'context_hash' => $this->reviewHash($receipt->id, $lines)];
    }

    public function reviewHash(string $receiptId, array $facts): string
    {
        return hash('sha256', json_encode([$receiptId, $facts], JSON_THROW_ON_ERROR));
    }

    public function quantityDecisions(
        GoodsReceipt $receipt,
        array $actor,
        array $lineIds,
        string $contextHash,
        string $reason,
        string $action
    ): array {
        if (trim($reason) === '' || $lineIds === [] || count(array_unique($lineIds)) !== count($lineIds)
            || array_diff($lineIds, $receipt->items->modelKeys()) !== []) {
            throw new AsabException('INVALID_EXCESS_DECISION', 'Select this receipt’s pending lines and provide a reason.', status: 422);
        }
        $review = $this->quantityReview($receipt);
        if (! hash_equals($review['context_hash'], $contextHash)) {
            $replay = $receipt->timelines()->where('event_type', $action === 'approve'
                ? TimelineEventType::APPROVAL_GRANTED : TimelineEventType::APPROVAL_DENIED)
                ->where('actor_id', $actor['user']->id)
                ->get()->first(fn ($event) => ($event->metadata['context_hash'] ?? null) === $contextHash
                    && ($event->metadata['line_ids'] ?? null) === $lineIds && $event->description === $reason);
            if ($replay) {
                foreach ($replay->metadata['decisions'] as $decision) {
                    $this->policy->assertMayDecide($actor, $decision);
                }
                return [];
            }
            throw new AsabException('STALE_EXCESS_REVIEW', 'The receipt or tolerance changed. Review the pending lines again.', status: 409);
        }

        $decisions = [];
        foreach ($lineIds as $id) {
            if (! array_key_exists($id, $review['lines'])) {
                throw new AsabException('INVALID_EXCESS_DECISION', 'Select pending excess lines on this receipt.', status: 422);
            }
            $decisions[$id] = $this->decide($actor, $review['lines'][$id]);
        }

        return $decisions;
    }

    public function auditQuantity(
        GoodsReceipt $receipt,
        AsabUser $actor,
        array $decisions,
        string $contextHash,
        string $reason,
        string $action
    ): void {
        OrderTimeline::create([
            'timelineable_type' => GoodsReceipt::class,
            'timelineable_id' => $receipt->id,
            'event_type' => $action === 'approve' ? TimelineEventType::APPROVAL_GRANTED : TimelineEventType::APPROVAL_DENIED,
            'title' => 'Direct purchase excess '.$action,
            'description' => $reason,
            'actor_id' => $actor->id,
            'actor_type' => AsabUser::class,
            'actor_name' => $actor->name,
            'occurred_at' => now(),
            'metadata' => [
                'context_hash' => $contextHash,
                'line_ids' => array_keys($decisions),
                'decisions' => $decisions,
            ],
        ]);
    }

    public function review(string $id, mixed $user): array
    {
        return DB::transaction(function () use ($id, $user) {
            $receipt = $this->lockReceipt($id);
            $actor = $this->actor($user, $receipt);

            $invoice = $receipt->invoice;
            return $this->quantityReview($receipt) + [
                'actor_roles' => $actor['roles'],
                'invoice' => $invoice ? [
                    'number' => $invoice->invoice_number,
                    'date' => $invoice->invoice_date?->toDateString(),
                    'tax_rate' => (int) $invoice->tax_rate,
                ] : null,
                'invoice_items' => $this->billableItems($receipt)->map(fn ($line) => [
                    'purchase_order_item_id' => $line->purchase_order_item_id,
                    'name' => $line->item_name,
                    'quantity' => (string) $this->billableQuantity($line),
                    'invoice_unit_price' => $this->priceFor($receipt, $line)?->__toString(),
                ])->values()->all(),
                'item_names' => $receipt->items->pluck('item_name', 'id')->all(),
            ];
        });
    }
}
