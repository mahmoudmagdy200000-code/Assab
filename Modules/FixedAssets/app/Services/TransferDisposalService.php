<?php

namespace Modules\FixedAssets\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Modules\BranchManagers\Models\BranchManager;
use Modules\Branch\Models\Branch;
use Modules\FixedAssets\Enums\RequestStatus;
use Modules\FixedAssets\Enums\TimelineEventType;
use Modules\FixedAssets\Enums\TransferDirection;
use Modules\FixedAssets\Enums\TransferDisposalKind;
use Modules\FixedAssets\Models\FixedAsset;
use Modules\FixedAssets\Models\TransferDisposalItem;
use Modules\FixedAssets\Models\TransferDisposalRequest;

class TransferDisposalService
{
    public function __construct(
        private readonly AttachmentService $attachmentService,
        private readonly TimelineService $timelineService,
        private readonly TransferReceiptEvidence $receipts,
    ) {}

    public function create(array $payload, BranchManager $manager): TransferDisposalRequest
    {
        return DB::transaction(function () use ($payload, $manager) {
            $kind = $payload['type'];
            $recipientBranch = null;
            if ($kind === TransferDisposalKind::TRANSFER_TO_BRANCH->value) {
                $sourceBranch = Branch::query()->findOrFail($manager->branch_id);
                $recipientBranch = Branch::query()->findOrFail($payload['branchId']);

                if ((string) $sourceBranch->id === (string) $recipientBranch->id
                    || ! $sourceBranch->asab_company_id
                    || ! $sourceBranch->asab_brand_id
                    || (string) $sourceBranch->asab_company_id !== (string) $recipientBranch->asab_company_id
                    || (string) $sourceBranch->asab_brand_id !== (string) $recipientBranch->asab_brand_id) {
                    throw new \RuntimeException('Transfer destination is outside the source company or brand scope.', 403);
                }
            }

            $request = TransferDisposalRequest::create([
                'kind' => $kind,
                'branch_id' => $manager->branch_id,
                'requested_by_id' => $manager->id,
                'recipient_branch_id' => $kind === TransferDisposalKind::TRANSFER_TO_BRANCH->value
                    ? ($payload['branchId'] ?? null)
                    : null,
                // Approval is a server-side lifecycle decision. The legacy client
                // flag is accepted for contract compatibility but never trusted.
                'auto_approve' => false,
                'disposal_date' => $kind === TransferDisposalKind::DISPOSAL->value
                    ? ($payload['disposalDate'] ?? null)
                    : null,
                'disposal_time' => $kind === TransferDisposalKind::DISPOSAL->value
                    ? ($payload['disposalTime'] ?? null)
                    : null,
                'disposal_method' => $kind === TransferDisposalKind::DISPOSAL->value
                    ? ($payload['disposalMethod'] ?? null)
                    : null,
                'direction' => $kind === TransferDisposalKind::TRANSFER_TO_BRANCH->value
                    ? TransferDirection::TO_BRANCH->value
                    : null,
                'status' => RequestStatus::PENDING->value,
                'approved_at' => null,
            ]);

            foreach ((array) ($payload['assets'] ?? []) as $index => $asset) {
                $assetId = $asset['assetId'] ?? null;
                if (! $assetId) {
                    continue;
                }

                $fixedAsset = FixedAsset::query()
                    ->where('id', $assetId)
                    ->where('branch_id', $manager->branch_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($kind === TransferDisposalKind::TRANSFER_TO_BRANCH->value) {
                    $items = $this->receipts->items($fixedAsset, lock: true);
                    $completed = $this->receipts->completed($fixedAsset, $items, $this->receipts->custodyRows($fixedAsset));
                    $active = $items->contains(fn ($item) => ! $completed->has($item->id)
                        && $item->status !== RequestStatus::REJECTED
                        && in_array($item->request->status, [RequestStatus::PENDING, RequestStatus::APPROVED], true));

                    if ($active) {
                        throw new \RuntimeException('Asset already has an active transfer request.', 409);
                    }
                }

                $itemStatus = RequestStatus::PENDING->value;

                $item = TransferDisposalItem::create([
                    'request_id' => $request->id,
                    'asset_id' => $assetId,
                    'transfer_reason' => $asset['transferReason'] ?? null,
                    'disposal_reason' => $asset['disposalReason'] ?? null,
                    'condition_description' => $asset['conditionDescription'] ?? null,
                    'status' => $itemStatus,
                ]);

                if (isset($asset['documentationPhotos']) && $asset['documentationPhotos'] instanceof UploadedFile) {
                    $this->attachmentService->store(
                        $asset['documentationPhotos'],
                        'documentation_photo',
                        $item,
                        $manager,
                    );
                }

                if (isset($asset['visualEvidence']) && $asset['visualEvidence'] instanceof UploadedFile) {
                    $this->attachmentService->store(
                        $asset['visualEvidence'],
                        'visual_evidence',
                        $item,
                        $manager,
                    );
                }
            }

            $eventType = match ($kind) {
                TransferDisposalKind::DISPOSAL->value => TimelineEventType::DISPOSED,
                default => TimelineEventType::TRANSFERRED,
            };

            $this->timelineService->log(
                $request,
                TimelineEventType::SUBMITTED,
                'Request submitted',
                $manager,
            );

            return $request->fresh(['items', 'recipientBranch', 'requestedBy']);
        });
    }

    public function paginateModifications(string $branchId, int $page = 1, int $perPage = 15): LengthAwarePaginator
    {
        // delegated elsewhere - see ModificationRequestService
        return new LengthAwarePaginator([], 0, $perPage, $page);
    }

    public function paginateTransfers(string $branchId, int $page = 1, int $perPage = 15): LengthAwarePaginator
    {
        return TransferDisposalItem::query()
            ->with([
                'asset:id,name,status,image,branch_id,asab_asset_id',
                'request:id,kind,branch_id,recipient_branch_id,status,direction,created_at',
                'request.branch:id,name',
                'request.recipientBranch:id,name',
            ])
            ->whereHas('request', function ($q) use ($branchId) {
                $q->where(function ($q2) use ($branchId) {
                    $q2->where('branch_id', $branchId)
                        ->orWhere('recipient_branch_id', $branchId);
                })->whereIn('kind', [
                    TransferDisposalKind::TRANSFER_TO_BRANCH->value,
                    TransferDisposalKind::EXTERNAL_TRANSFER->value,
                ]);
            })
            ->orderByDesc('created_at')
            ->paginate(perPage: $perPage, page: $page)
            ->through(fn ($item) => $this->hideCurrentAssetFromFormerBranch($item, $branchId));
    }

    public function paginateDisposals(string $branchId, int $page = 1, int $perPage = 15): LengthAwarePaginator
    {
        return TransferDisposalItem::query()
            ->with([
                'asset:id,name,image',
                'request:id,branch_id,kind,status,created_at',
                'request.branch:id,name',
            ])
            ->whereHas('request', function ($q) use ($branchId) {
                $q->where('branch_id', $branchId)
                    ->where('kind', TransferDisposalKind::DISPOSAL->value);
            })
            ->orderByDesc('created_at')
            ->paginate(perPage: $perPage, page: $page);
    }

    public function approveTransfer(string $requestId, string $branchId, BranchManager $manager): TransferDisposalRequest
    {
        return DB::transaction(function () use ($requestId, $branchId, $manager) {
            $resolvedRequestId = TransferDisposalRequest::query()->where('id', $requestId)->exists()
                ? $requestId
                : (TransferDisposalItem::query()->where('id', $requestId)->value('request_id') ?? $requestId);

            $request = TransferDisposalRequest::query()
                ->where('id', $resolvedRequestId)
                ->where('branch_id', $branchId)
                ->whereIn('kind', [
                    TransferDisposalKind::TRANSFER_TO_BRANCH->value,
                    TransferDisposalKind::EXTERNAL_TRANSFER->value,
                ])
                ->lockForUpdate()
                ->firstOrFail();

            if ($request->status?->value !== RequestStatus::PENDING->value) {
                throw new \RuntimeException('Only a pending transfer request can be approved.', 409);
            }

            $decidedAt = now();
            $request->update([
                'status' => RequestStatus::APPROVED->value,
                'approved_at' => $decidedAt,
            ]);

            $this->timelineService->log(
                $request,
                TimelineEventType::APPROVED,
                'Transfer approved',
                $manager,
                $decidedAt,
            );

            return $request->fresh();
        });
    }

    public function approveTransferItemDest(string $itemId, BranchManager $manager): TransferDisposalItem
    {
        return DB::transaction(function () use ($itemId, $manager) {
            $item = TransferDisposalItem::query()->lockForUpdate()->findOrFail($itemId);
            $req = TransferDisposalRequest::query()->whereKey($item->request_id)->lockForUpdate()->first();

            if (! $req || (string) $req->recipient_branch_id !== (string) $manager->branch_id) {
                throw new \RuntimeException('Only the destination branch manager may decide this item.');
            }

            if ($req->status?->value !== RequestStatus::APPROVED->value) {
                throw new \RuntimeException('Source approval is required before destination review.', 409);
            }

            if ($item->status?->value !== RequestStatus::PENDING->value) {
                throw new \RuntimeException('Item is no longer pending at destination.');
            }

            $decidedAt = now();
            $item->update([
                'status' => RequestStatus::PENDING_FINAL_APPROVAL->value,
                'dest_decided_by_id' => (string) $manager->id,
                'dest_decided_at' => $decidedAt,
            ]);

            $this->timelineService->log(
                $item,
                TimelineEventType::APPROVED,
                'Destination branch manager approved item',
                $manager,
                $decidedAt,
            );

            return $item->fresh(['request', 'asset']);
        });
    }

    public function rejectTransferItemDest(string $itemId, BranchManager $manager, string $reason): TransferDisposalItem
    {
        return DB::transaction(function () use ($itemId, $manager, $reason) {
            $item = TransferDisposalItem::query()->lockForUpdate()->findOrFail($itemId);
            $req = TransferDisposalRequest::query()->whereKey($item->request_id)->lockForUpdate()->first();

            if (! $req || (string) $req->recipient_branch_id !== (string) $manager->branch_id) {
                throw new \RuntimeException('Only the destination branch manager may decide this item.');
            }

            if ($req->status?->value !== RequestStatus::APPROVED->value) {
                throw new \RuntimeException('Source approval is required before destination review.', 409);
            }

            if ($item->status?->value !== RequestStatus::PENDING->value) {
                throw new \RuntimeException('Item is no longer pending at destination.');
            }

            $decidedAt = now();
            $item->update([
                'status' => RequestStatus::REJECTED->value,
                'rejection_reason' => $reason,
                'dest_decided_by_id' => (string) $manager->id,
                'dest_decided_at' => $decidedAt,
            ]);

            $this->timelineService->log(
                $item,
                TimelineEventType::REJECTED,
                'Destination branch manager rejected item',
                $manager,
                $decidedAt,
            );

            return $item->fresh(['request', 'asset']);
        });
    }

    public function transferDetails(string $itemId, string $branchId): ?TransferDisposalItem
    {
        $item = TransferDisposalItem::query()
            ->with([
                'asset.zone',
                'asset.assetType',
                'request.branch:id,name',
                'request.recipientBranch:id,name',
                'request.requestedBy:id,name',
                'timelines' => fn ($q) => $q->orderBy('occurred_at'),
                'documentationPhoto',
                'visualEvidence',
            ])
            ->where('id', $itemId)
            ->whereHas('request', function ($q) use ($branchId) {
                $q->where(function ($q2) use ($branchId) {
                    $q2->where('branch_id', $branchId)
                        ->orWhere('recipient_branch_id', $branchId);
                })->whereIn('kind', [
                    TransferDisposalKind::TRANSFER_TO_BRANCH->value,
                    TransferDisposalKind::EXTERNAL_TRANSFER->value,
                ]);
            })
            ->first();

        return $item ? $this->hideCurrentAssetFromFormerBranch($item, $branchId) : null;
    }

    private function hideCurrentAssetFromFormerBranch(TransferDisposalItem $item, string $branchId): TransferDisposalItem
    {
        if (! $this->receipts->allowsCurrentAsset($item, $branchId)) {
            $item->setRelation('asset', null);
        }

        return $item;
    }

    public function disposalDetails(string $itemId, string $branchId): ?TransferDisposalItem
    {
        return TransferDisposalItem::query()
            ->with([
                'asset.zone',
                'asset.assetType',
                'request.branch:id,name',
                'request.requestedBy:id,name',
                'timelines' => fn ($q) => $q->orderBy('occurred_at'),
                'visualEvidence',
                'documentationPhoto',
            ])
            ->where('id', $itemId)
            ->whereHas('request', function ($q) use ($branchId) {
                $q->where('branch_id', $branchId)
                    ->where('kind', TransferDisposalKind::DISPOSAL->value);
            })
            ->first();
    }
}
