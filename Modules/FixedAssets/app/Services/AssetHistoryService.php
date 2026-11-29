<?php

namespace Modules\FixedAssets\Services;

use Illuminate\Support\Carbon;
use Modules\FixedAssets\Enums\AssetStatus;
use Modules\FixedAssets\Enums\RequestStatus;
use Modules\FixedAssets\Enums\TransferDisposalKind;
use Modules\FixedAssets\Models\FixedAsset;
use Modules\FixedAssets\Models\ModificationRequest;
use Modules\FixedAssets\Models\TransferDisposalItem;
use Modules\Admin\Models\AssetCustodyTransfer;
use Modules\BranchManagers\Models\BranchManager;

class AssetHistoryService
{
    public function findForBranch(string $assetId, string $branchId): ?FixedAsset
    {
        $query = FixedAsset::query()
            ->with(['zone', 'assetType', 'branch'])
            ->where('id', $assetId)
            ->where(function ($q) use ($branchId, $assetId) {
                $q->where('branch_id', $branchId)
                    ->orWhereHas('transferDisposalItems', fn ($items) => $items
                        ->where('asset_id', $assetId)
                        ->whereNotNull('received_at')
                        ->whereHas('request', fn ($request) => $request
                            ->where(fn ($branches) => $branches
                                ->where('branch_id', $branchId)
                                ->orWhere('recipient_branch_id', $branchId))));
            });

        return $query->first();
    }

    public function buildPayload(FixedAsset $asset): array
    {
        $payload = [
            'assetId' => (string) $asset->id,
            'assetName' => (string) $asset->name,
            'assetCode' => (string) $asset->code,
            'location' => (string) ($asset->zone?->name ?? ''),
            'assetImage' => $asset->image ? asset('storage/'.$asset->image) : '',
        ];

        $photos = $this->buildPhotos($asset);
        if ($photos !== null) {
            $payload['photos'] = $photos;
        }

        $statusHistory = $this->buildStatusHistory($asset);
        if ($statusHistory !== null) {
            $payload['statusHistory'] = $statusHistory;
        }

        $transfers = $this->buildTransfers($asset);
        if ($transfers !== null) {
            $payload['transfers'] = $transfers;
        }

        $payload['custody'] = null;

        $financial = $this->buildFinancial($asset);
        if ($financial !== null) {
            $payload['financial'] = $financial;
        }

        return $payload;
    }

    private function buildPhotos(FixedAsset $asset): ?array
    {
        $history = $asset->photoHistory()
            ->orderByDesc('uploaded_at')
            ->orderByDesc('created_at')
            ->get();

        $photos = [];

        if ($asset->image) {
            $photos[] = [
                'id' => 'current',
                'imageUrl' => asset('storage/'.$asset->image),
                'updatedBy' => '',
                'date' => optional($asset->last_updated_at ?? $asset->updated_at)->toIso8601String() ?? '',
                'isCurrent' => true,
            ];
        }

        foreach ($history as $row) {
            $photos[] = [
                'id' => (string) $row->id,
                'imageUrl' => $row->path ? asset('storage/'.$row->path) : '',
                'updatedBy' => '',
                'date' => optional($row->uploaded_at ?? $row->created_at)->toIso8601String() ?? '',
                'isCurrent' => false,
            ];
        }

        if (empty($photos)) {
            return null;
        }

        return [
            'photos' => $photos,
            'totalCount' => count($photos),
        ];
    }

    private function buildStatusHistory(FixedAsset $asset): ?array
    {
        $rows = ModificationRequest::query()
            ->where('asset_id', $asset->id)
            ->where('status', RequestStatus::APPROVED->value)
            ->orderByDesc('approved_at')
            ->get();

        if ($rows->isEmpty()) {
            return null;
        }

        $statuses = $rows->map(function (ModificationRequest $r) {
            $status = $r->new_status instanceof AssetStatus ? $r->new_status : null;

            return [
                'id' => (string) $r->id,
                'date' => optional($r->approved_at ?? $r->updated_at)->toIso8601String() ?? '',
                'note' => (string) ($r->reason ?? ''),
                'status' => $status?->value ?? '',
                'statusColor' => $this->statusColor($status),
            ];
        })->all();

        return [
            'statuses' => $statuses,
            'totalCount' => count($statuses),
        ];
    }

    private function buildTransfers(FixedAsset $asset): ?array
    {
        $items = TransferDisposalItem::query()
            ->with(['request.branch', 'request.recipientBranch'])
            ->where('asset_id', $asset->id)
            ->whereHas('request', function ($q) {
                $q->whereIn('kind', [
                    TransferDisposalKind::TRANSFER_TO_BRANCH->value,
                    TransferDisposalKind::EXTERNAL_TRANSFER->value,
                ])->where('status', RequestStatus::APPROVED->value);
            })
            ->whereNotNull('received_at')
            ->whereNotNull('received_by_id')
            ->whereNotNull('received_branch_id')
            ->get();

        $sourceIds = $items->pluck('id')->map(fn ($id) => (string) $id)->all();
        $custodyRows = $asset->asab_asset_id
            ? AssetCustodyTransfer::query()->where('asset_id', $asset->asab_asset_id)->orderBy('transferred_at')->get()
            : collect();
        $custodyBySource = $custodyRows->filter(fn ($row) => $row->source_transfer_item_id !== null)
            ->keyBy(fn ($row) => (string) $row->source_transfer_item_id);

        $transfers = $items->map(function (TransferDisposalItem $item) use ($custodyBySource) {
                $req = $item->request;
                $custody = $custodyBySource->get((string) $item->id);
                $receiver = $item->received_by_id ? BranchManager::query()->find($item->received_by_id) : null;

                return [
                    'id' => (string) $item->id,
                    'date' => optional($item->received_at)->toIso8601String() ?? '',
                    'timestamp' => optional($item->received_at)->toIso8601String() ?? '',
                    'label' => 'Transfer',
                    'fromLocation' => (string) ($req?->branch?->name ?? ''),
                    'toLocation' => (string) ($req?->recipientBranch?->name ?? ''),
                    'fromEmployeeId' => $custody?->from_employee_id ? (string) $custody->from_employee_id : null,
                    'fromEmployeeName' => (string) ($custody?->from_name ?? ''),
                    'toEmployeeId' => $custody?->to_employee_id ? (string) $custody->to_employee_id : null,
                    'toEmployeeName' => (string) ($custody?->to_name ?? $receiver?->name ?? ''),
                    'reason' => (string) ($custody?->reason ?? $item->transfer_reason ?? ''),
                    'actorId' => (string) ($custody?->actor_id ?? $item->received_by_id),
                    'actorName' => (string) ($custody?->actor_name ?? $receiver?->name ?? ''),
                ];
            });

        $transfers = $transfers->concat($custodyRows
            ->filter(fn ($row) => $row->source_transfer_item_id === null)
            ->map(fn ($row) => [
                'id' => (string) $row->id,
                'date' => optional($row->transferred_at)->toIso8601String() ?? '',
                'timestamp' => optional($row->transferred_at)->toIso8601String() ?? '',
                'label' => 'Custody transfer',
                'fromLocation' => '',
                'toLocation' => '',
                'fromEmployeeId' => $row->from_employee_id ? (string) $row->from_employee_id : null,
                'fromEmployeeName' => (string) ($row->from_name ?? ''),
                'toEmployeeId' => $row->to_employee_id ? (string) $row->to_employee_id : null,
                'toEmployeeName' => (string) $row->to_name,
                'reason' => (string) $row->reason,
                'actorId' => (string) $row->actor_id,
                'actorName' => (string) ($row->actor_name ?? ''),
            ]));

        if ($transfers->isEmpty()) {
            return null;
        }

        $transfers = $transfers->sortBy('timestamp')->values()->all();

        return [
            'transfers' => $transfers,
            'totalCount' => count($transfers),
        ];
    }

    private function buildFinancial(FixedAsset $asset): ?array
    {
        $items = [];

        $items[] = [
            'label' => 'Purchase Value',
            'value' => $this->money($asset->value),
        ];

        if ($asset->acquired_at) {
            $items[] = [
                'label' => 'Acquisition Date',
                'value' => $asset->acquired_at->toDateString(),
            ];
            $items[] = [
                'label' => 'Age',
                'value' => $asset->acquired_at->diffForHumans(now(), [
                    'syntax' => Carbon::DIFF_ABSOLUTE,
                    'parts' => 2,
                ]),
            ];
        }

        if ($asset->last_updated_at) {
            $items[] = [
                'label' => 'Last Updated',
                'value' => $asset->last_updated_at->toIso8601String(),
            ];
        }

        if (empty($items)) {
            return null;
        }

        return ['items' => $items];
    }

    private function statusColor(?AssetStatus $status): string
    {
        return match ($status) {
            AssetStatus::EXCELLENT => '#22C55E',
            AssetStatus::NEED_ATTENTION => '#F59E0B',
            AssetStatus::PROBLEM => '#EF4444',
            default => '',
        };
    }

    private function money(mixed $value): string
    {
        $amount = number_format((float) $value, 2, '.', ',');

        return $amount.' SAR';
    }
}
