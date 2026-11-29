<?php

namespace Modules\BrandOwner\Services;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Modules\BrandOwner\Models\BrandOwner;
use Modules\FixedAssets\Enums\RequestStatus;
use Modules\FixedAssets\Enums\TimelineEventType;
use Modules\FixedAssets\Models\ModificationRequest;
use Modules\FixedAssets\Models\FixedAsset;
use Modules\FixedAssets\Models\Timeline;
use RuntimeException;
use Modules\Admin\Services\MobileBranchScopeService;

class BrandOwnerFixedAssetsModificationService
{
    public function list(BrandOwner $actor): Collection
    {
        $branchIds = app(MobileBranchScopeService::class)->visibleBranchIds($actor);

        return ModificationRequest::query()
            ->with(['asset:id,name,image', 'branch:id,name'])
            ->whereIn('branch_id', $branchIds)
            ->orderByDesc('created_at')
            ->get();
    }

    public function find(string $id, BrandOwner $actor): ModificationRequest
    {
        $branchIds = app(MobileBranchScopeService::class)->visibleBranchIds($actor);
        $req = ModificationRequest::query()
            ->with([
                'asset.zone',
                'asset.assetType',
                'branch:id,name',
                'requestedBy:id,name',
                'attachment',
                'timelines' => fn ($q) => $q->orderBy('occurred_at'),
            ])
            ->whereKey($id)
            ->whereIn('branch_id', $branchIds)
            ->first();

        if (! $req) {
            throw new ModelNotFoundException;
        }

        return $req;
    }

    public function approve(string $id, BrandOwner $actor): ModificationRequest
    {
        return DB::transaction(function () use ($id, $actor) {
            $req = $this->scopedRequestQuery($actor)->lockForUpdate()->findOrFail($id);

            $this->guardTerminal($req);

            $asset = FixedAsset::query()
                ->whereKey($req->asset_id)
                ->where('branch_id', $req->branch_id)
                ->lockForUpdate()
                ->firstOrFail();

            // Physical condition is a separate dimension from registration
            // status and custody. Only an approved modification changes it.
            $asset->update([
                'status' => $req->new_status,
                'last_updated_at' => now(),
            ]);

            $req->update([
                'status' => RequestStatus::APPROVED->value,
                'approved_at' => now(),
                'bo_decided_by_id' => $actor->id,
                'bo_decided_at' => now(),
            ]);

            $this->logTimeline($req, TimelineEventType::APPROVED, 'Approved by brand owner', $actor);
            Timeline::create([
                'timelineable_type' => $asset->getMorphClass(),
                'timelineable_id' => (string) $asset->id,
                'event_type' => TimelineEventType::UPDATED->value,
                'name' => 'Physical condition updated: '.($req->reason ?? ''),
                'actor_id' => (string) $actor->id,
                'occurred_at' => now(),
            ]);

            return $req->fresh(['asset', 'branch', 'timelines']);
        });
    }

    public function reject(string $id, BrandOwner $actor, string $reason): ModificationRequest
    {
        return DB::transaction(function () use ($id, $actor, $reason) {
            $req = $this->scopedRequestQuery($actor)->lockForUpdate()->findOrFail($id);

            $this->guardTerminal($req);

            $req->update([
                'status' => RequestStatus::REJECTED->value,
                'rejection_reason' => $reason,
                'rejected_at' => now(),
                'bo_decided_by_id' => $actor->id,
                'bo_decided_at' => now(),
            ]);

            $this->logTimeline($req, TimelineEventType::REJECTED, 'Rejected by brand owner', $actor);

            return $req->fresh(['asset', 'branch', 'timelines']);
        });
    }

    private function scopedRequestQuery(BrandOwner $actor): \Illuminate\Database\Eloquent\Builder
    {
        return ModificationRequest::query()->whereIn(
            'branch_id',
            app(MobileBranchScopeService::class)->visibleBranchIds($actor),
        );
    }

    private function guardTerminal(ModificationRequest $req): void
    {
        if (in_array($req->status?->value, [RequestStatus::APPROVED->value, RequestStatus::REJECTED->value], true)) {
            throw new RuntimeException('Request already decided.');
        }
    }

    private function logTimeline(ModificationRequest $req, TimelineEventType $type, string $name, BrandOwner $actor): void
    {
        Timeline::create([
            'timelineable_type' => $req->getMorphClass(),
            'timelineable_id' => (string) $req->id,
            'event_type' => $type->value,
            'name' => $name,
            'actor_id' => (string) $actor->id,
            'occurred_at' => now(),
        ]);
    }
}
