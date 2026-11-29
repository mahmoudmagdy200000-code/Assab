<?php

namespace Modules\BrandOwner\Services;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Modules\BrandOwner\Models\BrandOwner;
use Modules\FixedAssets\Enums\RequestStatus;
use Modules\FixedAssets\Enums\TimelineEventType;
use Modules\FixedAssets\Enums\TransferDisposalKind;
use Modules\FixedAssets\Models\Timeline;
use Modules\FixedAssets\Models\TransferDisposalRequest;
use Modules\FixedAssets\Models\TransferDisposalItem;
use Modules\Admin\Services\MobileBranchScopeService;
use RuntimeException;

class BrandOwnerFixedAssetsTransferService
{
    public function list(BrandOwner $actor): Collection
    {
        $branchIds = app(MobileBranchScopeService::class)->visibleBranchIds($actor);

        return TransferDisposalItem::query()
            ->with([
                'asset:id,name,image',
                'request:id,kind,branch_id,recipient_branch_id,created_at',
                'request.branch:id,name',
                'request.recipientBranch:id,name',
            ])
            ->whereHas('request', function ($q) {
                $q->where('kind', TransferDisposalKind::TRANSFER_TO_BRANCH->value);
            })
            ->whereHas('request', fn ($q) => $q->whereIn('branch_id', $branchIds))
            ->whereIn('status', [
                RequestStatus::PENDING_FINAL_APPROVAL->value,
                RequestStatus::APPROVED->value,
                RequestStatus::REJECTED->value,
            ])
            ->orderByDesc('created_at')
            ->get();
    }

    public function find(string $itemId, BrandOwner $actor): TransferDisposalItem
    {
        $branchIds = app(MobileBranchScopeService::class)->visibleBranchIds($actor);
        $item = TransferDisposalItem::query()
            ->with([
                'asset.zone',
                'asset.assetType',
                'request.branch:id,name',
                'request.recipientBranch:id,name',
                'request.requestedBy:id,name',
                'timelines' => fn ($q) => $q->orderBy('occurred_at'),
                'documentationPhoto',
            ])
            ->whereKey($itemId)
            ->whereHas('request', fn ($q) => $q
                ->where('kind', TransferDisposalKind::TRANSFER_TO_BRANCH->value)
                ->whereIn('branch_id', $branchIds))
            ->first();

        if (! $item) {
            throw new ModelNotFoundException;
        }

        return $item;
    }

    public function approve(string $itemId, BrandOwner $actor): TransferDisposalItem
    {
        return DB::transaction(function () use ($itemId, $actor) {
            $item = $this->scopedItemQuery($actor)->lockForUpdate()->findOrFail($itemId);

            $request = TransferDisposalRequest::query()->whereKey($item->request_id)->lockForUpdate()->firstOrFail();
            if ($request->status?->value !== RequestStatus::APPROVED->value) {
                throw new RuntimeException('Source branch approval is required before brand owner review.');
            }

            if ($item->status?->value !== RequestStatus::PENDING_FINAL_APPROVAL->value) {
                throw new RuntimeException('Brand owner can only act when status is pending_final_approval.');
            }

            $decidedAt = now();
            $item->update([
                'status' => RequestStatus::APPROVED->value,
                'bo_decided_by_id' => $actor->id,
                'bo_decided_at' => $decidedAt,
            ]);

            $this->logTimeline($item, TimelineEventType::APPROVED, 'Approved by brand owner', $actor, $decidedAt);

            return $item->fresh(['asset', 'request']);
        });
    }

    public function reject(string $itemId, BrandOwner $actor, string $reason): TransferDisposalItem
    {
        return DB::transaction(function () use ($itemId, $actor, $reason) {
            $item = $this->scopedItemQuery($actor)->lockForUpdate()->findOrFail($itemId);

            $request = TransferDisposalRequest::query()->whereKey($item->request_id)->lockForUpdate()->firstOrFail();
            if ($request->status?->value !== RequestStatus::APPROVED->value) {
                throw new RuntimeException('Source branch approval is required before brand owner review.');
            }

            if ($item->status?->value !== RequestStatus::PENDING_FINAL_APPROVAL->value) {
                throw new RuntimeException('Brand owner can only act when status is pending_final_approval.');
            }

            $decidedAt = now();
            $item->update([
                'status' => RequestStatus::REJECTED->value,
                'rejection_reason' => $reason,
                'bo_decided_by_id' => $actor->id,
                'bo_decided_at' => $decidedAt,
            ]);

            $this->logTimeline($item, TimelineEventType::REJECTED, 'Rejected by brand owner', $actor, $decidedAt);

            return $item->fresh(['asset', 'request']);
        });
    }

    private function scopedItemQuery(BrandOwner $actor): \Illuminate\Database\Eloquent\Builder
    {
        $branchIds = app(MobileBranchScopeService::class)->visibleBranchIds($actor);

        return TransferDisposalItem::query()->whereHas('request', fn ($q) => $q
            ->where('kind', TransferDisposalKind::TRANSFER_TO_BRANCH->value)
            ->whereIn('branch_id', $branchIds));
    }

    private function logTimeline(TransferDisposalItem $item, TimelineEventType $type, string $name, BrandOwner $actor, \DateTimeInterface $decidedAt): void
    {
        Timeline::create([
            'timelineable_type' => $item->getMorphClass(),
            'timelineable_id' => (string) $item->id,
            'event_type' => $type->value,
            'name' => $name,
            'actor_id' => (string) $actor->id,
            'occurred_at' => $decidedAt,
        ]);
    }
}
