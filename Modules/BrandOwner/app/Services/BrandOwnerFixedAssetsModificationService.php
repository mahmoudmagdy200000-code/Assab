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
use Modules\FixedAssets\Models\FixedAssetIncident;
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
                'incident.timelines',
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
        DB::transaction(function () use ($id, $actor) {
            [$req, $asset] = $this->lockRequestAndAsset($id, $actor);
            if ($req->incident_id && $req->incident()->lockForUpdate()->firstOrFail()->decision === null) {
                throw new AsabException('FIXED_ASSET_APP_UPDATE_REQUIRED',
                    'Choose a decision and provide a reason using the updated app.',
                    'اختر قراراً وأدخل السبب في التطبيق المحدّث.', 422);
            }
            $this->guardTerminal($req);
            $this->approveCondition($req, $asset, $actor);
        }, 3);

        return $this->find($id, $actor);
    }

    public function reject(string $id, BrandOwner $actor, string $reason): ModificationRequest
    {
        DB::transaction(function () use ($id, $actor, $reason) {
            [$req] = $this->lockRequestAndAsset($id, $actor);
            if ($req->incident_id) {
                $incident = $req->incident()->lockForUpdate()->firstOrFail();
                if ($incident->decision === null) {
                    $this->recordIncidentDecision($req, $actor, 'reject', $reason);

                    return;
                }
                if ($req->status === RequestStatus::REJECTED && $req->rejection_reason === $reason) {
                    return;
                }
            }
            $this->guardTerminal($req);
            $this->rejectCondition($req, $actor, $reason);
        }, 3);

        return $this->find($id, $actor);
    }

    public function decideIncident(string $id, BrandOwner $actor, string $decision, string $reason): FixedAssetIncident
    {
        return DB::transaction(function () use ($id, $actor, $decision, $reason) {
            [$req, $asset] = $this->lockRequestAndAsset($id, $actor);
            abort_unless($req->incident_id, 404);

            $incident = $this->recordIncidentDecision($req, $actor, $decision, $reason);
            if ($decision !== 'reject' && $req->status !== RequestStatus::APPROVED) {
                $this->approveCondition($req, $asset, $actor);
            }

            return $incident;
        }, 3);
    }

    private function recordIncidentDecision(ModificationRequest $req, BrandOwner $actor, string $decision, string $reason): FixedAssetIncident
    {
        $target = $decision === 'reject' ? RequestStatus::REJECTED : RequestStatus::APPROVED;
        if (in_array($req->status, [RequestStatus::APPROVED, RequestStatus::REJECTED], true) && $req->status !== $target) {
            throw new AsabException('FIXED_ASSET_CONDITION_ALREADY_DECIDED',
                'The proposed condition change already has a different outcome.',
                'سبق البت في تغيير الحالة المقترح بنتيجة مختلفة.', 409);
        }

        $incident = $this->incidents->decide($req->incident_id, $actor, $decision, $reason);
        if ($target === RequestStatus::REJECTED && $req->status !== $target) {
            $this->rejectCondition($req, $actor, $reason);
        }

        return $incident;
    }

    /** @return array{ModificationRequest, FixedAsset} */
    private function lockRequestAndAsset(string $id, BrandOwner $actor): array
    {
        $requests = $this->scopedRequestQuery($actor);
        $assetId = (clone $requests)->findOrFail($id)->asset_id;
        $asset = FixedAsset::withTrashed()->lockForUpdate()->findOrFail($assetId);

        return [$requests->lockForUpdate()->findOrFail($id), $asset];
    }

    private function approveCondition(ModificationRequest $req, FixedAsset $asset, BrandOwner $actor): void
    {
        if ($asset->trashed() || $asset->branch_id !== $req->branch_id) {
            throw new AsabException('FIXED_ASSET_CONDITION_ASSET_UNAVAILABLE',
                'The asset is no longer available in the branch of the proposed condition change.',
                'لم يعد الأصل متاحاً في الفرع الذي طلب تغيير الحالة.', 409);
        }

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
    }

    private function rejectCondition(ModificationRequest $req, BrandOwner $actor, string $reason): void
    {
        $req->update([
            'status' => RequestStatus::REJECTED->value,
            'rejection_reason' => $reason,
            'rejected_at' => now(),
            'bo_decided_by_id' => $actor->id,
            'bo_decided_at' => now(),
        ]);

        $this->logTimeline($req, TimelineEventType::REJECTED, 'Rejected by brand owner', $actor);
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
