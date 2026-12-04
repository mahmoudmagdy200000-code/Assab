<?php

namespace Modules\Purchase\Services;

use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Modules\Admin\Exceptions\AsabException;
use Modules\Admin\Models\AsabUser;
use Modules\Admin\Models\Operation;
use Modules\Admin\Services\OperationSequence;
use Modules\Purchase\Enums\OrderType;
use Modules\Purchase\Enums\ReturnRequiredAction;
use Modules\Purchase\Enums\ReturnStatus;
use Modules\Purchase\Enums\TimelineEventType;
use Modules\Purchase\Models\OrderTimeline;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Models\ReturnOrder;
use Modules\Purchase\Models\ReturnOrderItem;

class DirectPurchaseReturnService
{
    public function __construct(private readonly PurchaseTolerancePolicy $policy) {}

    public function supports(ReturnOrder $return): bool
    {
        return $return->purchaseOrder?->order_type === OrderType::DIRECT_SUPPLIER
            && in_array($return->required_action, [ReturnRequiredAction::CASH_REFUND, ReturnRequiredAction::CREDIT_FUTURE_ORDER], true);
    }

    public function lockReturn(string $id, ?array $allowedBranches = null): ReturnOrder
    {
        $returns = ReturnOrder::whereKey($id);
        if ($allowedBranches !== null) {
            $returns->whereIn('branch_id', $allowedBranches);
        }

        // Lock the source order before the return, just as the supplier document flow does.
        $order = PurchaseOrder::withoutGlobalScopes()
            ->whereIn('id', (clone $returns)->select('purchase_order_id'))
            ->where('order_type', OrderType::DIRECT_SUPPLIER)->lockForUpdate()->first();

        $return = $returns->lockForUpdate()->firstOrFail();
        if ($order) {
            $return->setRelation('purchaseOrder', $order->load('branch'));
        } else {
            $return->load('purchaseOrder.branch');
        }
        $return->load('items.purchaseOrderItem');

        return $return;
    }

    public function review(string $id, mixed $user): array
    {
        return DB::transaction(function () use ($id, $user) {
            $return = $this->lockReturn($id);
            $actor = $this->actor($return, $user);

            $review = $this->assessment($return);
            $document = $this->latestEvent($return, TimelineEventType::DOCUMENT_ATTACHED);
            return $review + [
                'actor_roles' => $actor['roles'],
                'document_ref' => $document?->metadata['document_ref'],
                'approved_source_ids' => $document ? array_keys($this->documentApprovals($return, $document->id)) : [],
                'evidence_items' => $return->items->map(fn ($line) => [
                    'return_item_id' => $line->id,
                    'purchase_order_item_id' => $line->purchase_order_item_id,
                    'name' => $line->item_name,
                    'quantity' => $line->return_quantity,
                    'credited_halalas' => $document?->metadata['line_halalas'][$line->id] ?? null,
                ])->all(),
            ];
        });
    }

    public function recordEvidence(string $id, mixed $user, array $input): array
    {
        return DB::transaction(function () use ($id, $user, $input) {
            $return = $this->lockReturn($id);
            $actor = $this->actor($return, $user);
            if (! in_array('branch-manager', $actor['roles'], true)) {
                throw new AsabException('PURCHASE_RETURN_EVIDENCE_FORBIDDEN', 'The assigned branch manager records the supplier document.', status: 403);
            }
            if (! in_array($return->status, [ReturnStatus::APPROVED, ReturnStatus::RESOLVED, ReturnStatus::CLOSED], true)
                || in_array($return->financial_status, ['reviewed_by_accountant', 'approved_by_head'], true)) {
                throw new AsabException('PURCHASE_RETURN_EVIDENCE_LOCKED', 'A supplier-confirmed return pending financial review is required.', status: 409);
            }

            $amounts = array_column($input['lines'], 'credited_halalas', 'return_item_id');
            if (count($amounts) !== count($input['lines'])
                || count($amounts) !== $return->items->count()
                || array_diff(array_keys($amounts), $return->items->modelKeys()) !== []) {
                throw new AsabException('PURCHASE_RETURN_LINE_EVIDENCE_REQUIRED', 'The supplier document must identify every return line.', status: 422);
            }
            $amounts = array_map('intval', $amounts);
            ksort($amounts);
            $evidence = ['document_ref' => $input['document_ref'], 'line_halalas' => $amounts,
                'document_type' => $return->required_action === ReturnRequiredAction::CASH_REFUND ? 'refund' : 'credit_note'];
            if ($this->latestEvent($return, TimelineEventType::DOCUMENT_ATTACHED)?->metadata != $evidence) {
                $this->audit($return, $actor['user'], TimelineEventType::DOCUMENT_ATTACHED, 'Supplier refund or credit note recorded', $evidence);
            }

            return $this->assessment($return);
        });
    }

    public function decide(string $id, mixed $user, array $input): array
    {
        return DB::transaction(function () use ($id, $user, $input) {
            $return = $this->lockReturn($id);
            $actor = $this->actor($return, $user);
            $review = $this->assessment($return);
            if (! $review['context_hash'] || ! hash_equals($review['context_hash'], $input['context_hash'])) {
                throw new AsabException('STALE_RETURN_REVIEW', 'Review the current supplier document and its line evidence.', status: 409);
            }

            $selected = array_intersect_key($review['lines'], array_flip($input['purchase_order_item_ids']));
            if (count($selected) !== count($input['purchase_order_item_ids'])) {
                throw new AsabException('INVALID_RETURN_DECISION_LINES', 'Select original purchase lines linked to this return.', status: 422);
            }
            $decisions = [];
            foreach ($selected as $sourceId => $comparison) {
                $decisions[$sourceId] = $comparison + ['actor_role' => $this->policy->assertMayDecide($actor, $comparison)];
            }
            $metadata = ['document_id' => $review['document_id'], 'context_hash' => $review['context_hash'], 'decisions' => $decisions];
            $last = $this->latestEvent($return, TimelineEventType::APPROVAL_GRANTED);
            if ($last?->actor_id === $actor['user']->id && $last->metadata == $metadata && $last->description === $input['reason']) {
                return $review;
            }
            if (in_array($return->financial_status, ['reviewed_by_accountant', 'approved_by_head'], true)) {
                throw new AsabException('PURCHASE_RETURN_EVIDENCE_LOCKED', 'Return the record for review before changing the operational decision.', status: 409);
            }
            $this->audit($return, $actor['user'], TimelineEventType::APPROVAL_GRANTED, $input['reason'], $metadata);
            if ($this->approvedEvidence($return)) {
                $return->update(['refund_amount' => (string) BigDecimal::of($review['total_halalas'])->withPointMovedLeft(2)]);
            }

            return $review;
        });
    }

    public function pendingRoles(ReturnOrder $return): array
    {
        if ($this->approvedEvidence($return)) {
            return [];
        }
        $review = $this->assessment($return);
        if ($review['lines'] === []) {
            return ['branch-manager'];
        }

        return array_values(array_unique(array_merge(...array_column($review['lines'], 'required_roles'))));
    }

    public function recordedRefund(ReturnOrder $return): ?string
    {
        $evidence = $this->supports($return) ? $this->approvedEvidence($return) : null;

        return $evidence ? (string) BigDecimal::of($evidence['total_halalas'])->withPointMovedLeft(2) : null;
    }

    public function assertFinancialReady(ReturnOrder $return, AsabUser $actor, bool $final): array
    {
        if (! $actor->hasAnyAsabRole([$final ? 'head' : 'accountant'])
            || $actor->company_id !== $return->purchaseOrder->branch?->asab_company_id
            || ($final && $actor->id === $return->reviewed_by_accountant_id)) {
            throw new AsabException('PURCHASE_FINANCIAL_ROLE_REQUIRED', 'This return requires an authorized accountant followed by a different head accountant.', status: 403);
        }
        $evidence = $this->approvedEvidence($return);
        if (! $return->handed_over_at || ! $evidence) {
            throw new AsabException('PURCHASE_RETURN_APPROVAL_REQUIRED', 'Confirm physical handover and approve the supplier document before financial review.', status: 409);
        }

        return $evidence;
    }

    public function queueForErp(ReturnOrder $return, AsabUser $actor, array $evidence): void
    {
        $existing = Operation::withoutGlobalScopes()->where('source_module', 'purchase_return')
            ->where('source_id', $return->id)->first();
        if ($existing) {
            return;
        }

        OperationSequence::createWithPublicId('PUR', fn (string $publicId) => Operation::create([
            'public_id' => $publicId,
            'company_id' => $actor->company_id,
            'branch_id' => $return->branch_id,
            'module_key' => 'purchases',
            'source_module' => 'purchase_return',
            'source_id' => $return->id,
            'operation_date' => today(),
            'status' => Operation::STATUS_FINAL,
            'amount' => -$evidence['total_halalas'],
            'approved_by_id' => $return->reviewed_by_accountant_id,
            'approved_at' => $return->reviewed_by_accountant_at,
            'final_approved_by_id' => $actor->id,
            'final_approved_at' => now(),
            'payload' => [
                'purchaseOrderId' => $return->purchase_order_id,
                'returnOrderId' => $return->id,
                'documentType' => $evidence['document_type'],
                'documentRef' => $evidence['document_ref'],
                'operationalApprovalIds' => $evidence['approval_ids'],
                'supplierCreditLineHalalas' => $evidence['line_halalas'],
            ],
        ]));
    }

    private function actor(ReturnOrder $return, mixed $user): array
    {
        $branch = $return->purchaseOrder?->branch;
        if (! $this->supports($return) || ! $branch || $branch->id !== $return->branch_id) {
            throw new AsabException('PURCHASE_RETURN_UNSUPPORTED', 'This return cannot enter direct supplier financial review.', status: 403);
        }

        return $this->policy->actor($user, $branch);
    }

    private function assessment(ReturnOrder $return): array
    {
        $document = $this->latestEvent($return, TimelineEventType::DOCUMENT_ATTACHED);
        if (! $document || $return->items->isEmpty()) {
            return ['context_hash' => null, 'lines' => []];
        }

        $credits = $document->metadata['line_halalas'];
        $branch = $return->purchaseOrder->branch;
        $settings = $this->policy->settings((string) $branch->asab_company_id, lock: true);
        $comparisons = [];
        foreach ($return->items->groupBy('purchase_order_item_id') as $sourceId => $lines) {
            $source = $lines->first()->purchaseOrderItem;
            if (! $source || $source->purchase_order_id !== $return->purchase_order_id) {
                throw new AsabException('PURCHASE_RETURN_LINE_EVIDENCE_REQUIRED', 'Return lines must belong to the original approved purchase.', status: 409);
            }
            $unit = BigDecimal::of($source->unit_price);
            $reference = $this->policy->approvedLineValue($source);
            $variance = BigDecimal::zero();
            foreach ($lines as $line) {
                $variance = $variance->plus(BigDecimal::of($credits[$line->id])->withPointMovedLeft(2)
                    ->minus($unit->multipliedBy($line->return_quantity))->abs());
            }

            $history = ReturnOrderItem::with('returnOrder')->where('purchase_order_item_id', $sourceId)
                ->where('return_order_id', '!=', $return->id)
                ->whereHas('returnOrder', fn ($query) => $query->where('purchase_order_id', $return->purchase_order_id)->where('branch_id', $return->branch_id))
                ->get();
            foreach ($history as $previous) {
                $previousDocument = $this->latestEvent($previous->returnOrder, TimelineEventType::DOCUMENT_ATTACHED);
                if ($previousDocument && isset($previousDocument->metadata['line_halalas'][$previous->id])
                    && isset($this->documentApprovals($previous->returnOrder, $previousDocument->id)[$sourceId])) {
                    $variance = $variance->plus(BigDecimal::of($previousDocument->metadata['line_halalas'][$previous->id])->withPointMovedLeft(2)
                        ->minus($unit->multipliedBy($previous->return_quantity))->abs());
                }
            }

            $comparisons[$sourceId] = $this->policy->compare($settings, $reference, $variance);
        }
        ksort($comparisons);

        return [
            'document_id' => $document->id,
            'total_halalas' => array_sum($credits),
            'lines' => $comparisons,
            'context_hash' => hash('sha256', json_encode([$return->id, $document->id, $credits, $comparisons], JSON_THROW_ON_ERROR)),
        ];
    }

    private function approvedEvidence(ReturnOrder $return): ?array
    {
        $document = $this->latestEvent($return, TimelineEventType::DOCUMENT_ATTACHED);
        if (! $document) {
            return null;
        }
        $documentedIds = array_keys($document->metadata['line_halalas']);
        $return->loadMissing('items');
        if (count($documentedIds) !== $return->items->count() || array_diff($documentedIds, $return->items->modelKeys()) !== []) {
            return null;
        }

        $byLine = $this->documentApprovals($return, $document->id);
        if (array_diff($return->items->pluck('purchase_order_item_id')->all(), array_keys($byLine)) !== []) {
            return null;
        }

        return $document->metadata + [
            'approval_ids' => $byLine,
            'total_halalas' => array_sum($document->metadata['line_halalas']),
        ];
    }

    private function documentApprovals(ReturnOrder $return, string $documentId): array
    {
        $approvals = $return->timelines()->where('event_type', TimelineEventType::APPROVAL_GRANTED)
            ->where('title', 'DEC-01 '.TimelineEventType::APPROVAL_GRANTED->value)
            ->where('metadata->document_id', $documentId)->latest('occurred_at')->orderByDesc('id')->get();
        $byLine = [];
        foreach ($approvals as $approval) {
            foreach (array_keys($approval->metadata['decisions']) as $lineId) {
                $byLine[$lineId] ??= $approval->id;
            }
        }

        return $byLine;
    }

    private function latestEvent(ReturnOrder $return, TimelineEventType $type): ?OrderTimeline
    {
        return $return->timelines()->where('event_type', $type)->where('title', 'like', 'DEC-01 %')
            ->latest('occurred_at')->orderByDesc('id')->first();
    }

    private function audit(ReturnOrder $return, AsabUser $actor, TimelineEventType $type, string $reason, array $metadata): void
    {
        $return->timelines()->create([
            'event_type' => $type, 'title' => 'DEC-01 '.$type->value, 'description' => $reason,
            'actor_id' => $actor->id, 'actor_type' => AsabUser::class, 'actor_name' => $actor->name,
            'occurred_at' => now(), 'metadata' => $metadata,
        ]);
    }
}
