<?php

namespace Modules\FixedAssets\Services;

use Illuminate\Support\Collection;
use Modules\Admin\Models\AssetCustodyTransfer;
use Modules\FixedAssets\Enums\ReceiveType;
use Modules\FixedAssets\Enums\RequestStatus;
use Modules\FixedAssets\Enums\TimelineEventType;
use Modules\FixedAssets\Enums\TransferDisposalKind;
use Modules\FixedAssets\Models\FixedAsset;
use Modules\FixedAssets\Models\ReceiveSession;
use Modules\FixedAssets\Models\Timeline;
use Modules\FixedAssets\Models\TransferDisposalItem;

class TransferReceiptEvidence
{
    public const LEGACY_EVENT = 'Asset received at branch via transfer';

    public function __construct(private readonly FixedAssetLinkResolver $links) {}

    public function items(FixedAsset $asset, bool $lock = false): Collection
    {
        $query = $asset->transferDisposalItems()->with([
            'request' => fn ($request) => $lock ? $request->lockForUpdate() : $request,
            'request.branch', 'request.recipientBranch',
        ]);

        return ($lock ? $query->lockForUpdate() : $query)->get()
            ->filter(fn ($item) => in_array($item->request?->kind, [
                TransferDisposalKind::TRANSFER_TO_BRANCH, TransferDisposalKind::EXTERNAL_TRANSFER,
            ], true));
    }

    public function custodyRows(FixedAsset $asset): Collection
    {
        $id = $this->links->asabAssetId($asset);

        return $id === null ? collect() : AssetCustodyTransfer::query()->where('asset_id', $id)->get();
    }

    public function allowsCurrentAsset(TransferDisposalItem $item, string $branchId): bool
    {
        $asset = $item->asset;
        $request = $item->request;
        if (! $asset || ! $request) {
            return false;
        }
        if ($asset->branch_id === $branchId) {
            return true;
        }

        return $request->recipient_branch_id === $branchId
            && $asset->branch_id === $request->branch_id
            && $request->status !== RequestStatus::REJECTED
            && $item->status !== RequestStatus::REJECTED
            && ! $this->hasReceiptEvidence($item, $asset);
    }

    public function hasReceiptEvidence(TransferDisposalItem $item, FixedAsset $asset): bool
    {
        if ($item->received_at !== null || $item->received_by_id !== null || $item->received_branch_id !== null) {
            return true;
        }
        if ($this->custodyRows($asset)->contains('source_transfer_item_id', $item->id)) {
            return true;
        }

        if ($item->dest_decided_by_id === null || $item->dest_decided_at === null) {
            return false;
        }
        // Count only events unexplained by a different durable receipt. An
        // ambiguous legacy event cannot prove completion, but is unsafe to replay.
        $events = $asset->timelines()->where('event_type', TimelineEventType::RECEIVED->value)
            ->where('name', self::LEGACY_EVENT)->where('actor_id', $item->dest_decided_by_id)
            ->where('occurred_at', '>=', $item->dest_decided_at)
            ->get()->countBy(fn ($event) => $event->occurred_at->toDateTimeString());
        if ($events->isEmpty()) {
            return false;
        }
        $known = $asset->transferDisposalItems()->whereKeyNot($item->id)
            ->where('received_by_id', $item->dest_decided_by_id)->whereNotNull('received_branch_id')
            ->whereIn('received_at', $events->keys()->all())
            ->get()->countBy(fn ($receipt) => $receipt->received_at->toDateTimeString());

        return $events->contains(fn ($count, $time) => $count > $known->get($time, 0));
    }

    /** Resolve evidence without rewriting historical records or relying on approval status. */
    public function completed(FixedAsset $asset, Collection $items, Collection $custodyRows): Collection
    {
        $custodyByItem = $custodyRows->whereNotNull('source_transfer_item_id')->keyBy('source_transfer_item_id');
        $completed = collect();
        $legacy = collect();
        foreach ($items as $item) {
            $request = $item->request;
            if (! $request?->recipient_branch_id || $request->branch_id === $request->recipient_branch_id) {
                continue;
            }
            if ($item->received_at !== null || $item->received_by_id !== null || $item->received_branch_id !== null) {
                if ($item->received_at && $item->received_by_id && $item->received_branch_id === $request->recipient_branch_id) {
                    $completed->put($item->id, ['at' => $item->received_at, 'actor' => $item->received_by_id]);
                }
                continue;
            }
            $custody = $custodyByItem->get($item->id);
            if ($custody !== null) {
                if ($custody->from_branch_id === $request->branch_id
                    && $custody->to_branch_id === $request->recipient_branch_id
                    && $custody->actor_type === 'branch_manager'
                    && $custody->actor_id && $custody->transferred_at) {
                    $completed->put($item->id, ['at' => $custody->transferred_at, 'actor' => $custody->actor_id]);
                }
                continue;
            }
            if (in_array($item->status, [RequestStatus::APPROVED, RequestStatus::PENDING_FINAL_APPROVAL], true)) {
                $legacy->push($item);
            }
        }
        if ($legacy->isEmpty()) {
            return $completed;
        }

        // Older mobile receipts have no transfer item foreign key. Require an
        // asset event and a uniquely correlated historical session and item.
        $events = $asset->timelines()->where('event_type', TimelineEventType::RECEIVED->value)
            ->where('name', self::LEGACY_EVENT)->whereNotNull('actor_id')->get();
        $matches = collect();
        foreach ($events as $event) {
            $sessions = ReceiveSession::query()->where('type', ReceiveType::FROM_BRANCH->value)
                ->doesntHave('items')
                ->where('received_by_id', $event->actor_id)->where('received_at', $event->occurred_at)
                ->limit(2)->get();
            if ($sessions->count() !== 1) {
                continue;
            }
            $session = $sessions->first();
            $candidateItems = $items->filter(function (TransferDisposalItem $item) use ($session, $completed) {
                $prior = $completed->get($item->id);

                return $item->request?->recipient_branch_id === $session->recipient_branch_id
                    && $item->created_at <= $session->received_at
                    && ($prior === null || $prior['at'] >= $session->received_at);
            });
            if ($candidateItems->count() !== 1) {
                continue;
            }
            $item = $candidateItems->first();
            if (! $legacy->contains('id', $item->id) || $item->dest_decided_by_id !== $event->actor_id
                || ! $item->dest_decided_at || $item->dest_decided_at > $event->occurred_at
                || Timeline::query()->where('event_type', TimelineEventType::RECEIVED->value)
                    ->where('name', self::LEGACY_EVENT)->where('actor_id', $event->actor_id)
                    ->where('occurred_at', $event->occurred_at)->count() !== 1) {
                continue;
            }
            $matches->push(['item' => $item->id, 'at' => $session->received_at, 'actor' => $event->actor_id]);
        }
        foreach ($matches->groupBy('item') as $id => $receipts) {
            if ($receipts->count() === 1) {
                $completed->put($id, $receipts->first());
            }
        }

        return $completed;
    }
}
