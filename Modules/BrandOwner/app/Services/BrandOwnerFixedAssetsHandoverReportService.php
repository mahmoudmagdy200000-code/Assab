<?php

namespace Modules\BrandOwner\Services;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Modules\BrandOwner\Models\BrandOwner;
use Modules\FixedAssets\Enums\RequestStatus;
use Modules\FixedAssets\Enums\TimelineEventType;
use Modules\FixedAssets\Models\MajorDiscrepancyRequest;
use Modules\FixedAssets\Models\Timeline;
use Modules\FixedAssets\Services\FixedAssetIncidentService;
use Modules\Admin\Exceptions\AsabException;
use RuntimeException;

class BrandOwnerFixedAssetsHandoverReportService
{
    public function __construct(private readonly FixedAssetIncidentService $incidents) {}

    public function list(BrandOwner $actor): Collection
    {
        $rows = $this->scopedRequests($actor)
            ->with([
                'handoverItem:id,handover_id,asset_name_snapshot,asset_image_snapshot',
                'branch:id,name',
                'incident',
            ])
            ->orderByDesc('created_at')
            ->get();

        $grouped = [];
        foreach ($rows->groupBy('handover_id') as $group) {
            /** @var MajorDiscrepancyRequest $first */
            $first = $group->first();
            $first->setRelation('groupedRequests', $group->values());
            $grouped[] = $first;
        }

        return new Collection($grouped);
    }

    public function find(string $id, BrandOwner $actor): MajorDiscrepancyRequest
    {
        $req = $this->scopedRequests($actor)
            ->with([
                'handover.sender:id,name',
                'handover.branch:id,name',
                'handover.recipient',
                'handover.signatures',
                'handoverItem',
                'asset',
                'branch:id,name',
                'incident',
                'timelines' => fn ($q) => $q->orderBy('occurred_at'),
            ])
            ->find($id);

        if (! $req) {
            throw new ModelNotFoundException;
        }

        $siblings = $this->scopedRequests($actor)
            ->with([
                'handoverItem:id,handover_id,asset_name_snapshot,asset_image_snapshot,value_snapshot,recipient_note,recipient_photo_path',
                'asset:id,name,image',
                'incident',
            ])
            ->where('handover_id', $req->handover_id)
            ->where('branch_id', $req->branch_id)
            ->orderBy('created_at')
            ->get();

        $req->setRelation('groupedRequests', $siblings);

        return $req;
    }

    public function approve(string $id, BrandOwner $actor, string $warningNote): MajorDiscrepancyRequest
    {
        return DB::transaction(function () use ($id, $actor, $warningNote) {
            $req = $this->scopedRequests($actor)->lockForUpdate()->findOrFail($id);
            if ($req->incident_id) {
                $this->incidents->decide($req->incident_id, $actor, 'close_without_charge', $warningNote);

                return $this->find($id, $actor);
            }

            $this->guardTerminal($req);

            $req->update([
                'status' => RequestStatus::APPROVED->value,
                'warning_note' => $warningNote,
                'bo_decided_by_id' => $actor->id,
                'bo_decided_at' => now(),
            ]);

            $this->logTimeline($req, TimelineEventType::APPROVED, 'Approved by brand owner', $actor);

            return $req->fresh(['handover', 'handoverItem', 'asset', 'branch']);
        });
    }

    public function salaryDeduction(string $id, BrandOwner $actor, string $amount, string $reason): MajorDiscrepancyRequest
    {
        $req = $this->scopedRequests($actor)->findOrFail($id);
        if (! $req->incident_id || ! preg_match('/^([0-9]{1,10})(?:\.([0-9]{1,2}))?$/D', $amount, $parts)) {
            throw new AsabException('FIXED_ASSET_APP_UPDATE_REQUIRED',
                'Use the updated app and a documented loss or damage incident.',
                'استخدم التطبيق المحدّث وواقعة فقد أو تلف موثقة.', 422);
        }

        $halalas = (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
        $this->incidents->decide($req->incident_id, $actor, 'charge', $reason, $halalas);

        return $this->find($id, $actor);
    }

    public function reject(string $id, BrandOwner $actor, string $reason): MajorDiscrepancyRequest
    {
        return DB::transaction(function () use ($id, $actor, $reason) {
            $req = $this->scopedRequests($actor)->lockForUpdate()->findOrFail($id);
            if ($req->incident_id) {
                $this->incidents->decide($req->incident_id, $actor, 'reject', $reason);

                return $this->find($id, $actor);
            }

            $this->guardTerminal($req);

            $req->update([
                'status' => RequestStatus::REJECTED->value,
                'rejection_reason' => $reason,
                'bo_decided_by_id' => $actor->id,
                'bo_decided_at' => now(),
            ]);

            $this->logTimeline($req, TimelineEventType::REJECTED, 'Rejected by brand owner', $actor);

            return $req->fresh(['handover', 'handoverItem', 'asset', 'branch']);
        });
    }

    private function scopedRequests(BrandOwner $actor): Builder
    {
        return MajorDiscrepancyRequest::query()
            ->whereIn('branch_id', $this->incidents->ownerBranches($actor)->select('id'))
            ->whereHas('handover', fn (Builder $q) => $q->whereColumn('fixed_asset_handovers.branch_id', 'fixed_asset_major_discrepancy_requests.branch_id'))
            ->whereHas('handoverItem', fn (Builder $q) => $q
                ->whereColumn('fixed_asset_handover_items.handover_id', 'fixed_asset_major_discrepancy_requests.handover_id')
                ->whereColumn('fixed_asset_handover_items.asset_id', 'fixed_asset_major_discrepancy_requests.asset_id'))
            ->where(fn (Builder $q) => $q->whereNull('incident_id')
                ->orWhereIn('incident_id', $this->incidents->forOwner($actor)
                    ->whereColumn('fixed_asset_incidents.fixed_asset_id', 'fixed_asset_major_discrepancy_requests.asset_id')
                    ->whereColumn('fixed_asset_incidents.branch_id', 'fixed_asset_major_discrepancy_requests.branch_id')->select('id')));
    }

    private function guardTerminal(MajorDiscrepancyRequest $req): void
    {
        if (in_array($req->status?->value, [
            RequestStatus::APPROVED->value,
            RequestStatus::REJECTED->value,
            RequestStatus::SALARY_DEDUCTION->value,
        ], true)) {
            throw new RuntimeException('Request already decided.');
        }
    }

    private function logTimeline(MajorDiscrepancyRequest $req, TimelineEventType $type, string $name, BrandOwner $actor): void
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
