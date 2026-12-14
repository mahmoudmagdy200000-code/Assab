<?php

namespace Modules\Purchase\Services;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Http\Middleware\EnsureAsabRole;
use Modules\Admin\Http\Middleware\ResolveTenant;
use Modules\Admin\Models\ApprovalStep;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\Operation;
use Modules\Admin\Services\TenantBranchResolver;
use Modules\Admin\Support\TenantContext;
use Modules\Purchase\Enums\OrderType;
use Modules\Purchase\Models\GoodsReceipt;
use Modules\Purchase\Models\PurchaseInvoice;

/** Receipt/invoice price decisions only. Excess release and financial approval remain separate. */
class ReceiptPriceApprovalService
{
    public function __construct(private readonly DirectPurchaseReceiptService $direct) {}

    public function review(string $receiptId, mixed $actor): array
    {
        return DB::transaction(function () use ($receiptId, $actor) {
            $receipt = $this->direct->lockReceipt($receiptId);
            // Procurement may inspect a standard receipt, but only the scoped branch/brand
            // decision makers can authorize a tolerance exception.
            $authorization = $this->authorize($actor, $receipt, allowProcurementReview: true);
            $actor = $authorization['user'];
            $invoice = PurchaseInvoice::where('goods_receipt_id', $receiptId)->firstOrFail();
            return $this->reviewData($receipt, $invoice) + ['actor_roles' => $authorization['roles']];
        });
    }

    public function approve(string $receiptId, mixed $actor, array $data): Operation
    {
        return DB::transaction(function () use ($receiptId, $actor, $data) {
            $receipt = $this->direct->lockReceipt($receiptId);
            $authorization = $this->authorize($actor, $receipt);
            $actor = $authorization['user'];
            $invoice = PurchaseInvoice::where('goods_receipt_id', $receiptId)->lockForUpdate()->firstOrFail();
            $review = $this->reviewData($receipt, $invoice);
            if (! hash_equals($review['context_hash'], $data['context_hash'])) {
                throw new AsabException('STALE_PRICE_REVIEW', 'Invoice or receipt changed; review again.', status: 409);
            }
            $ids = $data['receipt_item_ids'];
            sort($ids);
            $owned = array_column($review['lines'], 'receipt_item_id');
            if (count($ids) !== count(array_unique($ids)) || array_diff($ids, $owned) !== []) {
                throw new AsabException('INVALID_PRICE_LINES', 'Every approved line must belong to this receipt.', status: 422);
            }
            $direct = $this->direct->supports($receipt);
            $payload = ['context_hash' => $this->contextHash($receipt, $invoice), 'receipt_item_ids' => $ids, 'reason' => $data['reason'],
                'receipt_hash' => $this->receiptHash($receipt),
                'approved_targets' => array_column(array_filter($review['lines'], fn ($line) => in_array($line['receipt_item_id'], $ids, true)), 'invoice_available_halalas', 'receipt_item_id')];
            $payload['decisions'] = $this->directDecisions($review, $authorization, $ids);
            $payload['approved_quantities'] = array_column(
                array_filter($review['lines'], fn ($line) => in_array($line['receipt_item_id'], $ids, true)),
                'available_qty',
                'receipt_item_id',
            );
            $existing = $this->currentOperation($receipt, $direct ? $ids[0] : null);
            // Intrinsic replay suppression also covers callers without an HTTP idempotency key.
            if ($existing && $this->valid($existing, $receipt, $invoice) && $existing->payload == $payload
                && (! $direct || count(array_filter($ids, fn ($id) =>
                    ($receipt->cost_adjustment_meta['price_approval_ids'][$id] ?? null) === $existing->id)) === count($ids))) {
                return $existing;
            }
            app(DirectPurchaseFinancialReview::class)->assertReceiptEditable($receipt);
            if (! $direct && $existing && ! $existing->trashed() && $existing->status === Operation::STATUS_APPROVED) {
                $existing->update(['status' => Operation::STATUS_REJECTED, 'reject_reason' => 'superseded']);
                $this->audit($existing, $actor, 'supersede', 'superseded by a new price decision');
            }
            $operation = Operation::create([
                'public_id' => 'PP-'.strtoupper(bin2hex(random_bytes(6))),
                'company_id' => $receipt->purchaseOrder->branch->asab_company_id,
                'branch_id' => $receipt->purchaseOrder->branch_id,
                'module_key' => 'purchases', 'source_module' => 'purchase_price_decision',
                'source_id' => $receipt->id, 'payload' => $payload,
                'amount' => (int) round((float) $invoice->amount_before_tax * 100),
                'status' => Operation::STATUS_APPROVED,
                'approved_by_id' => $actor->id, 'approved_at' => now(), 'operation_date' => today(),
            ]);
            $step = $this->audit($operation, $actor, 'approve', $data['reason']);
            $step->update(['meta' => ['provenance_version' => 1, 'seal' => $this->seal($operation->fresh(), $step)]]);
            $meta = $receipt->cost_adjustment_meta ?? [];
            if ($direct) {
                foreach ($ids as $id) {
                    $meta['price_approval_ids'][$id] = $operation->id;
                }
            } else {
                $meta['price_approval_id'] = $operation->id;
            }
            $receipt->update(['cost_adjustment_meta' => $meta]);
            app(GoodsReceiptService::class)->reconcileApprovedInvoice($receipt);
            return $operation->fresh();
        });
    }

    public function revoke(string $receiptId, string $decisionId, mixed $actor, string $reason): Operation
    {
        return DB::transaction(function () use ($receiptId, $decisionId, $actor, $reason) {
            $receipt = $this->direct->lockReceipt($receiptId);
            $authorization = $this->authorize($actor, $receipt);
            $actor = $authorization['user'];
            $operation = Operation::withoutGlobalScopes()->whereKey($decisionId)
                ->where('source_module', 'purchase_price_decision')->where('source_id', $receiptId)
                ->where('company_id', $receipt->purchaseOrder->branch->asab_company_id)
                ->where('branch_id', $receipt->purchaseOrder->branch_id)->whereNull('deleted_at')
                ->lockForUpdate()->firstOrFail();
            $decisions = $operation->payload['decisions'] ?? [];
            if ($decisions === []) {
                throw new AsabException('INVALID_PRICE_DECISION', 'The decision has no verified purchase tolerance lines.', status: 409);
            }
            foreach ($decisions as $assessment) {
                app(PurchaseTolerancePolicy::class)->assertMayDecide($authorization, $assessment);
            }
            if ($operation->status !== Operation::STATUS_REJECTED) {
                app(DirectPurchaseFinancialReview::class)->assertReceiptEditable($receipt);
                $operation->update(['status' => Operation::STATUS_REJECTED, 'reject_reason' => $reason,
                    'rejected_by_id' => $actor->id, 'rejected_at' => now()]);
                $this->audit($operation, $actor, 'revoke', $reason);
                app(GoodsReceiptService::class)->reconcileApprovedInvoice($receipt);
            }
            return $operation->fresh();
        });
    }

    /**
     * T3.1 / REG-DEC-05 / REG-DEC-06: Reject price variance, retain approved PO baseline,
     * and flag awaiting_corrected_document.
     */
    public function reject(string $receiptId, mixed $actor, string $reason, ?array $data = null): GoodsReceipt
    {
        return DB::transaction(function () use ($receiptId, $actor, $reason, $data) {
            $receipt = $this->direct->lockReceipt($receiptId);
            // Procurement may reject a standard-route variance and request a corrected
            // supplier document; this does not grant tolerance approval. Direct orders
            // still enter the strict direct-actor branch in authorize().
            $authorization = $this->authorize($actor, $receipt, allowProcurementReview: true);
            $actor = $authorization['user'];

            if ($this->direct->supports($receipt)) {
                app(DirectPurchaseFinancialReview::class)->assertReceiptEditable($receipt);
                $invoice = PurchaseInvoice::where('goods_receipt_id', $receiptId)->lockForUpdate()->firstOrFail();
                $review = $this->reviewData($receipt, $invoice);
                if (! hash_equals($review['context_hash'], $data['context_hash'] ?? '')) {
                    throw new AsabException('STALE_PRICE_REVIEW', 'Invoice or receipt changed; review again.', status: 409);
                }
                $ids = $data['receipt_item_ids'] ?? [];
                $decisions = $this->directDecisions($review, $authorization, $ids);
                $meta = $receipt->cost_adjustment_meta ?? [];
                foreach ($ids as $id) {
                    unset($meta['price_approval_ids'][$id]);
                }
                $receipt->update(['cost_adjustment_meta' => $meta]);
                $receipt->timelines()->create([
                    'event_type' => \Modules\Purchase\Enums\TimelineEventType::APPROVAL_DENIED,
                    'title' => 'Direct purchase price rejected',
                    'description' => $reason,
                    'actor_id' => $actor->id,
                    'actor_type' => AsabUser::class,
                    'actor_name' => $actor->name,
                    'occurred_at' => now(),
                    'metadata' => ['context_hash' => $review['context_hash'], 'decisions' => $decisions],
                ]);
            }

            $existing = $this->currentOperation($receipt);
            if ($existing && ! $existing->trashed() && $existing->status === Operation::STATUS_APPROVED) {
                $existing->update([
                    'status' => Operation::STATUS_REJECTED,
                    'reject_reason' => $reason,
                    'rejected_by_id' => $actor->id,
                    'rejected_at' => now(),
                ]);
                $this->audit($existing, $actor, 'supersede', $reason);
            }

            $meta = $receipt->cost_adjustment_meta ?? [];
            $meta['awaiting_corrected_document'] = true;
            $meta['price_rejection_reason'] = $reason;
            $meta['rejected_by_id'] = $actor->id;
            $meta['rejected_at'] = now()->toISOString();
            $receipt->update([
                'cost_adjustment_status' => 'awaiting_corrected_document',
                'cost_adjustment_meta' => $meta,
            ]);

            app(GoodsReceiptService::class)->reconcileApprovedInvoice($receipt);

            return $receipt->fresh();
        });
    }

    /** IDs authorized for this exact immutable invoice/receipt revision; no fallback to older decisions. */
    public function authorizedLines(GoodsReceipt $receipt, PurchaseInvoice $invoice): array
    {
        if ($this->direct->supports($receipt)) {
            return array_keys($this->directApprovedTargets($receipt, $invoice, true));
        }
        if ($receipt->purchaseOrder?->order_type !== OrderType::VIA_PURCHASING_OFFICER) {
            return [];
        }
        $operation = $this->currentOperation($receipt);
        return $operation && $this->valid($operation, $receipt, $invoice)
            ? $operation->payload['receipt_item_ids'] : [];
    }

    /** A changed invoice cannot erase a previously posted authorized value. It remains the
     * approved baseline, without authorizing the new delta. Revocation/deletion/auth loss denies this too. */
    public function previousApprovedTargets(GoodsReceipt $receipt, PurchaseInvoice $invoice): array
    {
        if ($this->direct->supports($receipt)) {
            return $this->directApprovedTargets($receipt, $invoice, false);
        }
        if ($receipt->purchaseOrder?->order_type !== OrderType::VIA_PURCHASING_OFFICER) {
            return [];
        }
        $op = $this->currentOperation($receipt);
        return $op && $this->valid($op, $receipt, $invoice, false) ? ($op->payload['approved_targets'] ?? []) : [];
    }
    private function currentOperation(GoodsReceipt $receipt, ?string $lineId = null): ?Operation
    {
        $meta = $receipt->cost_adjustment_meta ?? [];
        $id = $lineId === null ? ($meta['price_approval_id'] ?? null) : ($meta['price_approval_ids'][$lineId] ?? null);

        return $id ? Operation::withoutGlobalScopes()->whereKey($id)->first() : null;
    }

    private function directApprovedTargets(GoodsReceipt $receipt, PurchaseInvoice $invoice, bool $current): array
    {
        $targets = [];
        foreach ($receipt->cost_adjustment_meta['price_approval_ids'] ?? [] as $lineId => $operationId) {
            $op = Operation::withoutGlobalScopes()->whereKey($operationId)->first();
            if ($op && $this->valid($op, $receipt, $invoice, $current)
                && in_array($lineId, $op->payload['receipt_item_ids'], true)) {
                $targets[$lineId] = $op->payload['approved_targets'][$lineId];
            }
        }

        return $targets;
    }

    private function valid(Operation $op, GoodsReceipt $receipt, PurchaseInvoice $invoice, bool $requireCurrent = true): bool
    {
        $receipt->loadMissing('purchaseOrder.branch');
        if ($op->trashed() || $op->status !== Operation::STATUS_APPROVED || ! $op->approved_at
            || $op->rejected_at !== null || $op->reject_reason !== null
            || $op->module_key !== 'purchases' || $op->source_module !== 'purchase_price_decision'
            || (string) $op->source_id !== (string) $receipt->id
            || (string) $op->branch_id !== (string) $receipt->purchaseOrder->branch_id
            || (string) $op->company_id !== (string) $receipt->purchaseOrder->branch->asab_company_id
            || ($op->payload['receipt_hash'] ?? null) !== $this->receiptHash($receipt)
            || ($requireCurrent && ($op->payload['context_hash'] ?? null) !== $this->approvalContextHash($op, $receipt, $invoice))
            || ! is_array($op->payload['receipt_item_ids'] ?? null)) {
            return false;
        }
        $step = ApprovalStep::where('operation_id', $op->id)->where('action', 'approve')->first();
        if (! $step || ! $step->occurred_at || $step->stage_id !== 'approved'
            || (string) $step->actor_user_id !== (string) $op->approved_by_id
            || ! is_string($step->meta['seal'] ?? null)
            || ! hash_equals($this->seal($op, $step), $step->meta['seal'])) {
            return false;
        }
        $actor = AsabUser::withoutGlobalScopes()->find($op->approved_by_id);
        if (! $actor) {
            return false;
        }
        try {
            $hasDecisionEvidence = array_key_exists('decisions', $op->payload)
                || array_key_exists('approved_quantities', $op->payload);
            $legacyStandardProcurement = ! $this->direct->supports($receipt) && ! $hasDecisionEvidence;
            // Wave5 standard approvals used the scoped procurement issuer contract.
            // Retain that identity only for reading/reconciling old, fully sealed rows;
            // approve() and revoke() continue using strict current decision-maker auth.
            $authorization = $legacyStandardProcurement
                ? $this->authorizeLegacyStandardProcurementRead($actor, $receipt)
                : $this->authorize($actor, $receipt);
            // Older standard-route approvals predate per-line decision evidence. Their
            // immutable audit seal and legacy context hash remain the authority; do not
            // reinterpret or rewrite historical receipt values during upgrade.
            if ($this->direct->supports($receipt) || $hasDecisionEvidence) {
                foreach ($op->payload['receipt_item_ids'] as $lineId) {
                    $decision = $op->payload['decisions'][$lineId] ?? null;
                    $line = $receipt->items->find($lineId);
                    if (! $decision || ! $line || (float) $line->quantity_available_posted !== (float) ($op->payload['approved_quantities'][$lineId] ?? -1)
                        || ! in_array($decision['actor_role'], $authorization['roles'], true)) {
                        return false;
                    }
                }
            }
        } catch (AsabException $e) {
            return false;
        }
        return true;
    }

    private function seal(Operation $op, ApprovalStep $step): string
    {
        $key = config('app.key');
        if (! is_string($key) || $key === '') {
            throw new AsabException('PRICE_APPROVAL_KEY_UNAVAILABLE', 'Server approval key unavailable.', status: 503);
        }
        // Bind the audit event, actor, tenant, receipt, values and exact revision. Seeded columns are insufficient.
        return hash_hmac('sha256', json_encode(['receipt-price-v1', $op->id, $op->company_id, $op->branch_id,
            $op->source_id, $op->approved_by_id, $op->approved_at->toISOString(), $op->amount,
            $op->payload, $step->id, $step->actor_user_id, $step->occurred_at->toISOString()], JSON_THROW_ON_ERROR), $key);
    }

    public function contextHash(GoodsReceipt $receipt, PurchaseInvoice $invoice): string
    {
        $receipt->loadMissing(['items', 'purchaseOrder.branch']);
        return hash('sha256', json_encode([
            $receipt->id, $receipt->purchaseOrder->branch->asab_company_id,
            $receipt->purchaseOrder->branch_id, $receipt->purchaseOrder->order_type->value,
            ($receipt->cost_adjustment_meta ?? [])['invoice_price_revision'] ?? 0,
            $this->invoiceFacts($invoice), $this->receiptHash($receipt),
            $receipt->cost_adjustment_meta['invoice_line_prices'] ?? null,
        ], JSON_THROW_ON_ERROR));
    }

    /** Preserve verification of sealed standard approvals written before v2 context hashes. */
    private function approvalContextHash(Operation $operation, GoodsReceipt $receipt, PurchaseInvoice $invoice): string
    {
        if (array_key_exists('decisions', $operation->payload)
            || array_key_exists('approved_quantities', $operation->payload)) {
            return $this->contextHash($receipt, $invoice);
        }

        $receipt->loadMissing(['items', 'purchaseOrder.branch']);
        return hash('sha256', json_encode([
            $receipt->id, $receipt->purchaseOrder->branch->asab_company_id,
            $receipt->purchaseOrder->branch_id, $receipt->purchaseOrder->order_type->value,
            ($receipt->cost_adjustment_meta ?? [])['invoice_price_revision'] ?? 0,
            $this->invoiceFacts($invoice), $this->receiptHash($receipt),
            ...($this->direct->supports($receipt) ? [$receipt->cost_adjustment_meta['invoice_line_prices'] ?? null] : []),
        ], JSON_THROW_ON_ERROR));
    }

    private function receiptHash(GoodsReceipt $receipt): string
    {
        if ($this->direct->supports($receipt)) {
            $lines = $receipt->items->sortBy('id')->map(fn ($line) => [
                $line->id, $line->purchase_order_item_id, $line->item_id, (string) $line->quantity_received, (string) $line->unit_price,
            ])->values()->all();

            return hash('sha256', json_encode($lines, JSON_THROW_ON_ERROR));
        }

        $lines = $receipt->items->sortBy('id')->map(fn ($line) => [
            (string) $line->id, (string) $line->item_id, (string) $line->quantity_received,
            (string) $line->quantity_available_posted, (string) $line->quantity_excess_reserved,
            (string) $line->unit_price, $line->excess_status,
        ])->values()->all();
        return hash('sha256', json_encode($lines, JSON_THROW_ON_ERROR));
    }

    public function invoiceFacts(PurchaseInvoice $invoice): array
    {
        return [$invoice->id, $invoice->invoice_number, $invoice->invoice_date?->toDateString(),
            (string) $invoice->amount_before_tax, (string) $invoice->tax_rate,
            (string) $invoice->deduction_amount, $invoice->deduction_details];
    }

    private function reviewData(GoodsReceipt $receipt, PurchaseInvoice $invoice): array
    {
        $receipt->loadMissing('items');
        $items = $receipt->items->filter(fn ($line) => (float) $line->quantity_received > 0)->sortBy('id')->values();
        if ($this->direct->supports($receipt)) {
            $lines = [];
            $approvedIds = $this->authorizedLines($receipt, $invoice);
            foreach ($items as $line) {
                $price = $this->direct->priceFor($receipt, $line);
                $available = (float) ($line->quantity_available_posted ?? $line->quantity_received);
                $reserved = (float) $line->quantity_excess_reserved;
                $assessment = $price === null || $reserved > 0 || $available <= 0
                    ? null : $this->direct->assessment($receipt, $line, includeReserved: false);
                $lines[] = ['receipt_item_id' => $line->id, 'item_id' => $line->item_id,
                    'quantity_received' => $line->quantity_received, 'available_qty' => $available,
                    'reserved_qty' => $reserved, 'po_unit_price' => $line->unit_price,
                    'invoice_unit_price' => $price !== null ? (string) $price : null,
                    'price_approved' => in_array($line->id, $approvedIds, true),
                    'price_changed' => $price !== null && ! $price->isEqualTo($line->unit_price),
                    'invoice_available_halalas' => $price !== null
                        ? $price->multipliedBy((string) $available)->withPointMovedRight(2)->toScale(0, RoundingMode::HALF_UP)->toInt()
                        : null,
                    'assessment' => $assessment];
            }

            return ['receipt_id' => $receipt->id, 'invoice_id' => $invoice->id,
                'amount_before_tax' => $invoice->amount_before_tax,
                'context_hash' => $this->direct->reviewHash($receipt->id, [
                    $this->contextHash($receipt, $invoice), array_column($lines, 'assessment', 'receipt_item_id'),
                ]),
                'lines' => $lines];
        }
        $weights = $items->map(fn ($line) => max(0.01, (float) $line->quantity_received * max(0.01, (float) $line->unit_price)));
        $total = (int) round((float) $invoice->amount_before_tax * 100);
        $allocated = 0;
        $lines = [];
        $approvedIds = $this->authorizedLines($receipt, $invoice);
        foreach ($items as $index => $line) {
            $share = $index === $items->count() - 1 ? $total - $allocated
                : (int) round($total * $weights[$index] / max(0.01, $weights->sum()));
            $allocated += $share;
            $available = max(0, (float) ($line->quantity_available_posted ?? $line->quantity_received));
            $reserved = max(0, (float) $line->quantity_excess_reserved);
            $availableShare = $available <= 0 ? 0 : ($reserved > 0
                ? (int) round($share * $available / max(0.001, $available + $reserved)) : $share);
            $price = $this->direct->priceFor($receipt, $line);
            $assessment = $price === null || $reserved > 0 || $available <= 0
                ? null : $this->direct->assessment($receipt, $line, includeReserved: false);
            $invoiceAvailableHalalas = $price !== null
                ? $price->multipliedBy((string) $available)->withPointMovedRight(2)->toScale(0, RoundingMode::HALF_UP)->toInt()
                : $availableShare;
            $lines[] = ['receipt_item_id' => $line->id, 'item_id' => $line->item_id,
                'quantity_received' => $line->quantity_received, 'available_qty' => $available,
                'reserved_qty' => $reserved, 'po_unit_price' => $line->unit_price,
                'invoice_unit_price' => $price !== null ? (string) $price : null,
                'price_approved' => in_array($line->id, $approvedIds, true),
                'price_changed' => $price !== null && ! $price->isEqualTo($line->unit_price),
                'invoice_line_halalas' => $share, 'invoice_available_halalas' => $invoiceAvailableHalalas,
                'invoice_reserved_halalas' => $share - $availableShare,
                'assessment' => $assessment];
        }
        return ['receipt_id' => $receipt->id, 'invoice_id' => $invoice->id,
            'amount_before_tax' => $invoice->amount_before_tax,
            'context_hash' => $this->direct->reviewHash($receipt->id, [
                $this->contextHash($receipt, $invoice), array_column($lines, 'assessment', 'receipt_item_id'),
            ]), 'lines' => $lines];
    }
    private function directDecisions(array $review, array $actor, array $ids): array
    {
        $lines = array_column($review['lines'], null, 'receipt_item_id');
        if ($ids === [] || count($ids) !== count(array_unique($ids)) || array_diff($ids, array_keys($lines)) !== []) {
            throw new AsabException('INVALID_PRICE_LINES', 'Select valid lines on this receipt.', status: 422);
        }
        $decisions = [];
        foreach ($ids as $id) {
            $decisions[$id] = $this->direct->decide($actor, $lines[$id]['assessment']);
        }

        return $decisions;
    }

    private function audit(Operation $operation, AsabUser $actor, string $action, string $reason): ApprovalStep
    {
        return ApprovalStep::create(['operation_id' => $operation->id,
            'stage_id' => $action === 'approve' ? 'approved' : 'rejected', 'action' => $action,
            'actor_user_id' => $actor->id, 'actor_label' => $actor->name, 'note' => $reason, 'occurred_at' => now()]);
    }

    /**
     * Resolve the same scoped tolerance authority for standard and direct receipts.
     * Procurement fallback is read-only and used only by the legacy review screen.
     */
    public function authorize(mixed $actor, GoodsReceipt $receipt, bool $allowProcurementReview = false): array
    {
        $receipt->loadMissing('purchaseOrder.branch');
        if ($this->direct->supports($receipt)) {
            return $this->direct->actor($actor, $receipt);
        }
        if ($receipt->purchaseOrder?->order_type !== OrderType::VIA_PURCHASING_OFFICER) {
            throw new AsabException('PURCHASE_VARIANCE_UNSUPPORTED', 'This receipt cannot enter procurement review.', status: 403);
        }
        try {
            return app(PurchaseTolerancePolicy::class)->actor($actor, $receipt->purchaseOrder->branch);
        } catch (AsabException $e) {
            if (! $allowProcurementReview) {
                throw $e;
            }
        }

        return $this->authorizeLegacyStandardProcurementRead($actor, $receipt);
    }

    /** Historical sealed standard approvals can be read only through their original procurement contract. */
    private function authorizeLegacyStandardProcurementRead(mixed $actor, GoodsReceipt $receipt): array
    {
        $receipt->loadMissing('purchaseOrder.branch');
        if ($this->direct->supports($receipt)
            || $receipt->purchaseOrder?->order_type !== OrderType::VIA_PURCHASING_OFFICER) {
            throw new AsabException('PRICE_APPROVAL_FORBIDDEN', 'Historical procurement evidence is unavailable for this receipt.', status: 403);
        }
        $saved = app(TenantContext::class);
        $ctx = new TenantContext;
        app()->instance(TenantContext::class, $ctx);
        try {
            $request = Request::create('/api/v1/procurement/receipt-price-approval');
            $request->setUserResolver(fn () => $actor);
            $response = app(ResolveTenant::class)->handle($request, fn ($r) =>
                app(EnsureAsabRole::class)->handle($r, fn () => response()->json([]), 'procurement'));
            $company = (string) $receipt->purchaseOrder?->branch?->asab_company_id;
            if ($response->getStatusCode() !== 200 || $ctx->roleKey !== 'procurement' || $company === '') {
                throw new AsabException('PRICE_APPROVAL_FORBIDDEN', 'Active procurement authorization required.', status: 403);
            }
            if ($ctx->isPlatform && $ctx->scope !== 'all') {
                // Restricted platform grants still resolve against the target tenant's hierarchy.
                $ctx->isPlatform = false;
                $ctx->companyId = $company;
                $ctx->companyIds = [$company];
            }
            if (! $ctx->isPlatform && ! in_array($company, $ctx->companyIds(), true)) {
                throw new AsabException('PRICE_APPROVAL_FORBIDDEN', 'Company outside procurement scope.', status: 403);
            }
            $branches = app(TenantBranchResolver::class)->legacyBranchIds($ctx);
            if ($branches !== null && ! in_array((string) $receipt->purchaseOrder->branch_id, $branches, true)) {
                throw new AsabException('PRICE_APPROVAL_FORBIDDEN', 'Branch outside procurement scope.', status: 403);
            }
        } finally {
            app()->instance(TenantContext::class, $saved);
        }

        return ['user' => $actor, 'roles' => ['procurement']];
    }
}
