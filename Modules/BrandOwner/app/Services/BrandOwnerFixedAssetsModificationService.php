<?php

namespace Modules\BrandOwner\Services;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Modules\BrandOwner\Models\BrandOwner;
use Modules\FixedAssets\Enums\RequestStatus;
use Modules\FixedAssets\Enums\TimelineEventType;
use Modules\FixedAssets\Models\ModificationRequest;
use Modules\FixedAssets\Models\FixedAsset;
use Modules\FixedAssets\Models\Timeline;
use Modules\FixedAssets\Services\FixedAssetIncidentService;
use Modules\Admin\Exceptions\AsabException;
use RuntimeException;

class BrandOwnerFixedAssetsModificationService
{
    public function __construct(private readonly FixedAssetIncidentService $incidents) {}

    public function list(BrandOwner $actor): Collection
    {
        return $this->scopedRequestQuery($actor)
            ->with(['asset:id,name,image', 'branch:id,name', 'incident'])
            ->orderByDesc('created_at')
            ->get();
    }

    public function find(string $id, BrandOwner $actor): ModificationRequest
    {
        $req = $this->scopedRequestQuery($actor)
            ->with([
                'asset.zone',
                'asset.assetType',
                'branch:id,name',
                'requestedBy:id,name',
                'attachment',
                'incident',
                'timelines' => fn ($q) => $q->orderBy('occurred_at'),
            ])
            ->whereKey($id)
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

            if ($req->incident_id) {
                throw new AsabException('FIXED_ASSET_APP_UPDATE_REQUIRED',
                    'Choose a decision and provide a reason using the updated app.',
                    'اختر قراراً وأدخل السبب في التطبيق المحدّث.', 422);
            }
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

            if ($req->incident_id) {
                $this->incidents->decide($req->incident_id, $actor, 'reject', $reason);

                return $this->find($id, $actor);
            }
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

    private function scopedRequestQuery(BrandOwner $actor): Builder
    {
        return ModificationRequest::query()
            ->whereIn('branch_id', $this->incidents->ownerBranches($actor)->select('id'))
            ->where(fn (Builder $q) => $q->whereNull('incident_id')
                ->orWhereIn('incident_id', $this->incidents->forOwner($actor)
                    ->whereColumn('fixed_asset_incidents.fixed_asset_id', 'fixed_asset_modification_requests.asset_id')
                    ->whereColumn('fixed_asset_incidents.branch_id', 'fixed_asset_modification_requests.branch_id')->select('id')));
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
