<?php

namespace Modules\FixedAssets\Services;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\BranchManagers\Models\BranchManager;
use Modules\Branch\Models\Branch;
use Modules\FixedAssets\Enums\AssetStatus;
use Modules\FixedAssets\Enums\RequestStatus;
use Modules\FixedAssets\Enums\TimelineEventType;
use Modules\FixedAssets\Models\AssetType;
use Modules\FixedAssets\Models\FixedAsset;
use Modules\FixedAssets\Models\PendingReceipt;
use Modules\FixedAssets\Models\ReceiveItem;
use Modules\FixedAssets\Models\ReceiveSession;
use Modules\FixedAssets\Models\TransferDisposalItem;
use Modules\FixedAssets\Models\TransferDisposalRequest;

class ReceiveAssetsService
{
    public function __construct(
        private readonly TimelineService $timelineService,
        private readonly FixedAssetLinkResolver $links,
        private readonly TransferReceiptEvidence $receipts,
        private readonly AssetZoneService $zones,
    ) {}

    public function pendingList(string $branchId): Collection
    {
        $pending = PendingReceipt::query()
            ->where('recipient_branch_id', $branchId)
            ->where('status', 'pending')
            ->orderBy('created_at')
            ->get()
            ->map(fn (PendingReceipt $p) => [
                'id' => (string) $p->id,
                'source_type' => 'pending',
                'type' => 'from_finance',
                'from_branch_id' => '',
                'from_branch_name' => '',
                'to_branch_id' => $branchId,
                'asset_name' => (string) $p->asset_name,
                'asset_code' => (string) $p->asset_code,
                'asset_image' => $p->asset_image,
            ]);

        $transfers = TransferDisposalItem::query()
            ->with(['request.branch:id,name', 'asset:id,name,code,image,branch_id,asab_asset_id'])
            ->whereHas('request', fn ($q) => $q->where('recipient_branch_id', $branchId)
                ->where('status', RequestStatus::APPROVED->value))
            ->where('status', RequestStatus::APPROVED->value)
            ->orderBy('created_at')
            ->get()
            ->filter(fn (TransferDisposalItem $i) => $i->asset
                && $i->asset->branch_id === $i->request->branch_id
                && $i->asset->branch_id !== $branchId
                && ! $this->receipts->hasReceiptEvidence($i, $i->asset))
            ->map(fn (TransferDisposalItem $i) => [
                'id' => (string) $i->id,
                'source_type' => 'transfer',
                'type' => 'from_branch',
                'from_branch_id' => (string) ($i->request?->branch_id ?? ''),
                'from_branch_name' => (string) ($i->request?->branch?->name ?? ''),
                'to_branch_id' => $branchId,
                'asset_name' => (string) ($i->asset?->name ?? ''),
                'asset_code' => (string) ($i->asset?->code ?? ''),
                'asset_image' => $i->asset?->image,
            ]);

        return $pending->concat($transfers)->values();
    }

    public function findIncoming(string $requestId, string $branchId, bool $recipientOnly = true): array
    {
        $pending = PendingReceipt::query()
            ->where('id', $requestId)
            ->where('recipient_branch_id', $branchId)
            ->first();

        if ($pending) {
            return ['type' => 'pending', 'model' => $pending, 'viewer_role' => 'recipient'];
        }

        $item = TransferDisposalItem::query()
            ->with(['request.branch:id,name', 'request.recipientBranch:id,name', 'asset:id,name,code,image,branch_id,zone_id,asset_type_id,asab_asset_id'])
            ->where('id', $requestId)
            ->whereHas('request', function ($q) use ($branchId, $recipientOnly) {
                if ($recipientOnly) {
                    $q->where('recipient_branch_id', $branchId);

                    return;
                }
                $q->where(function ($q2) use ($branchId) {
                    $q2->where('recipient_branch_id', $branchId)
                        ->orWhere('branch_id', $branchId);
                });
            })
            ->first();

        if ($item) {
            $role = (string) $item->request?->recipient_branch_id === $branchId
                ? 'recipient'
                : 'sender';

            return ['type' => 'transfer', 'model' => $item, 'viewer_role' => $role];
        }

        $fallback = $this->resolveIncomingFallback($requestId, $branchId, $recipientOnly);
        if ($fallback) {
            return $fallback;
        }

        throw new ModelNotFoundException("Incoming asset not found: {$requestId}");
    }

    /**
     * Tolerate clients that send request_id, asset_id, or pending receipt's source id
     * instead of the TransferDisposalItem.id / PendingReceipt.id expected by the list endpoint.
     *
     * @return array{type: string, model: mixed}|null
     */
    private function resolveIncomingFallback(string $id, string $branchId, bool $recipientOnly = true): ?array
    {
        $byRequest = TransferDisposalItem::query()
            ->with(['request.branch:id,name', 'request.recipientBranch:id,name', 'asset:id,name,code,image,branch_id,zone_id,asset_type_id,asab_asset_id'])
            ->where('request_id', $id)
            ->whereHas('request', function ($q) use ($branchId, $recipientOnly) {
                if ($recipientOnly) {
                    $q->where('recipient_branch_id', $branchId);

                    return;
                }
                $q->where(function ($q2) use ($branchId) {
                    $q2->where('recipient_branch_id', $branchId)
                        ->orWhere('branch_id', $branchId);
                });
            })
            ->orderBy('created_at')
            ->get();

        if ($byRequest->count() === 1) {
            $first = $byRequest->first();
            $role = (string) $first->request?->recipient_branch_id === $branchId ? 'recipient' : 'sender';
            Log::info('ReceiveAssets fallback: matched by request_id', [
                'request_id' => $id, 'branch_id' => $branchId, 'item_id' => (string) $first->id, 'role' => $role,
            ]);

            return ['type' => 'transfer', 'model' => $first, 'viewer_role' => $role];
        }

        if ($byRequest->count() > 1) {
            Log::warning('ReceiveAssets fallback: ambiguous request_id with multiple items', [
                'request_id' => $id, 'branch_id' => $branchId, 'item_count' => $byRequest->count(),
            ]);
        }

        $byAsset = TransferDisposalItem::query()
            ->with(['request.branch:id,name', 'request.recipientBranch:id,name', 'asset:id,name,code,image,branch_id,zone_id,asset_type_id,asab_asset_id'])
            ->where('asset_id', $id)
            ->whereHas('request', function ($q) use ($branchId, $recipientOnly) {
                $q->where('status', '!=', RequestStatus::REJECTED->value);
                if ($recipientOnly) {
                    $q->where('recipient_branch_id', $branchId);

                    return;
                }
                $q->where(function ($q2) use ($branchId) {
                    $q2->where('recipient_branch_id', $branchId)
                        ->orWhere('branch_id', $branchId);
                });
            })
            ->where(function ($q) {
                $q->whereNull('status')
                    ->orWhere('status', '!=', RequestStatus::REJECTED->value);
            })
            ->orderByDesc('created_at')
            ->first();

        if ($byAsset) {
            $role = (string) $byAsset->request?->recipient_branch_id === $branchId ? 'recipient' : 'sender';
            Log::info('ReceiveAssets fallback: matched by asset_id', [
                'asset_id' => $id, 'branch_id' => $branchId, 'item_id' => (string) $byAsset->id, 'role' => $role,
            ]);

            return ['type' => 'transfer', 'model' => $byAsset, 'viewer_role' => $role];
        }

        $existsElsewhere = PendingReceipt::query()->where('id', $id)->exists()
            || TransferDisposalItem::query()->where('id', $id)->exists()
            || TransferDisposalRequest::query()->where('id', $id)->exists();

        if ($existsElsewhere) {
            Log::warning('ReceiveAssets 403: id exists but not for this branch', [
                'id' => $id, 'viewer_branch_id' => $branchId,
            ]);

            throw new \RuntimeException("Forbidden: incoming asset belongs to another branch: {$id}", 403);
        }

        return null;
    }

    /** Receipt image stored during the current confirm attempt — removed if the DB transaction rolls back. */
    private ?string $pendingImagePath = null;

    public function confirmSingle(string $requestId, string $type, array $itemPayload, BranchManager $manager): array
    {
        $this->pendingImagePath = null;

        try {
            return DB::transaction(function () use ($requestId, $type, $itemPayload, $manager) {
                $this->assertValidZoneAndType($itemPayload, $manager->branch_id);

                $incoming = $this->findIncoming($requestId, $manager->branch_id);

                return $incoming['type'] === 'transfer'
                    ? $this->confirmTransfer($incoming['model'], $type, $itemPayload, $manager)
                    : $this->confirmPending($incoming['model'], $type, $itemPayload, $manager);
            });
        } catch (\Throwable $e) {
            // Disk writes don't roll back with the transaction — without this every
            // failed confirm leaked an orphaned file under fixed-assets/receipts.
            if ($this->pendingImagePath !== null) {
                \Illuminate\Support\Facades\Storage::disk('local')->delete($this->pendingImagePath);
                $this->pendingImagePath = null;
            }
            throw $e;
        }
    }

    private function assertValidZoneAndType(array $itemPayload, string $branchId): void
    {
        $zoneId = (string) ($itemPayload['assignedZoneId'] ?? '');
        $typeId = (string) ($itemPayload['assetTypeId'] ?? '');

        if (! $this->zones->lockActiveZone($branchId, $zoneId)) {
            throw new \RuntimeException('Selected zone is not valid for this branch.', 422);
        }

        $typeValid = AssetType::query()
            ->where('id', $typeId)
            ->where('is_active', true)
            ->exists();

        if (! $typeValid) {
            throw new \RuntimeException('Selected asset type is not valid.', 422);
        }
    }

    private function confirmPending(PendingReceipt $pending, string $type, array $itemPayload, BranchManager $manager): array
    {
        /** @var PendingReceipt $locked */
        $locked = PendingReceipt::query()
            ->where('id', $pending->id)
            ->where('recipient_branch_id', $manager->branch_id)
            ->lockForUpdate()
            ->firstOrFail();

        if ($locked->status === 'received' || $locked->received_at !== null) {
            $existingItem = ReceiveItem::query()
                ->where('pending_receipt_id', $locked->id)
                ->first();

            if ($existingItem !== null && $this->payloadMatchesReceiveItem($itemPayload, $existingItem)) {
                return [
                    'session_id' => (string) $existingItem->receive_session_id,
                    'received_count' => 1,
                    'idempotent_replay' => true,
                ];
            }

            throw new \RuntimeException('Pending receipt has already been received with different details.', 409);
        }

        $asabAsset = null;
        if ($locked->asab_asset_id !== null) {
            $asabAsset = \Modules\Admin\Models\Asset::withoutGlobalScope('tenant')
                ->whereKey($locked->asab_asset_id)
                ->lockForUpdate()
                ->first();

            if ($asabAsset === null || (string) $asabAsset->branch_id !== (string) $manager->branch_id) {
                throw new \RuntimeException('Linked asset does not belong to this branch.', 403);
            }

            if ($asabAsset->status !== 'pending_branch') {
                throw new \RuntimeException("Linked asset is not in pending_branch status ({$asabAsset->status}).", 422);
            }
        }

        $session = ReceiveSession::create([
            'recipient_branch_id' => $manager->branch_id,
            'received_by_id' => $manager->id,
            'type' => $type,
            'received_at' => now(),
        ]);

        $uploadedImage = $itemPayload['image'] ?? null;
        $imageHash = $uploadedImage instanceof UploadedFile && $uploadedImage->getRealPath()
            ? hash_file('sha256', $uploadedImage->getRealPath())
            : null;
        $imagePath = $this->storeImage($uploadedImage);

        $documented = $asabAsset !== null && ($asabAsset->original_value_documented ?? ($asabAsset->cost !== null));
        $documentedValueSar = $documented
            ? round(((int) $asabAsset->cost) / 100, 2)
            : 0;

        $preferredCode = trim((string) $locked->asset_code);
        $fixedAssetCompanyId = $asabAsset?->company_id
            ?? FixedAssetCompanyResolver::forBranch($manager->branch_id)
            ?? FixedAssetCompanyResolver::LEGACY_SCOPE;
        $codeExistsInCompany = fn (string $code): bool => FixedAsset::withTrashed()
            ->where('company_id', $fixedAssetCompanyId)
            ->where('code', $code)
            ->exists();
        $assetCode = ($preferredCode !== '' && ! $codeExistsInCompany($preferredCode))
            ? $preferredCode
            : ($preferredCode !== '' ? $preferredCode.'-'.Str::upper(Str::random(4)) : 'FA-'.Str::upper(Str::random(6)));

        $fixedAsset = FixedAsset::create([
            'asab_asset_id' => $locked->asab_asset_id,
            'company_id' => $fixedAssetCompanyId,
            'name' => $locked->asset_name,
            'code' => $assetCode,
            'image' => $imagePath ?? $locked->asset_image,
            'branch_id' => $manager->branch_id,
            'zone_id' => $itemPayload['assignedZoneId'],
            'asset_type_id' => $itemPayload['assetTypeId'],
            'assigned_to_type' => BranchManager::class,
            'assigned_to_id' => $manager->id,
            'status' => $this->resolveStatusFromCounts($itemPayload),
            'value' => $documentedValueSar,
            'acquired_at' => $asabAsset?->purchased_at ?? now(),
            'custody_started_at' => now(),
            'last_updated_at' => now(),
        ]);

        ReceiveItem::create([
            'receive_session_id' => $session->id,
            'pending_receipt_id' => $locked->id,
            'fixed_asset_id' => $fixedAsset->id,
            'assigned_zone_id' => $itemPayload['assignedZoneId'],
            'asset_type_id' => $itemPayload['assetTypeId'],
            'asset_count' => (int) ($itemPayload['assetCount'] ?? 0),
            'excellent_count' => (int) ($itemPayload['excellentCount'] ?? 0),
            'need_attention_count' => (int) ($itemPayload['needAttentionCount'] ?? 0),
            'problem_count' => (int) ($itemPayload['problemCount'] ?? 0),
            'image_path' => $imagePath,
            'image_hash' => $imageHash,
        ]);

        $locked->update([
            'status' => 'received',
            'received_at' => now(),
        ]);

        // Close the loop with the dashboard: stamp the asab_assets row so the
        // accountant's register flips to pending_accountant with the receiver
        // recorded. withoutGlobalScope: mobile requests carry no asab tenant.
        if ($asabAsset !== null) {
            $updated = \Modules\Admin\Models\Asset::withoutGlobalScope('tenant')
                ->whereKey($asabAsset->id)
                ->where('status', 'pending_branch')
                ->update([
                    'status' => 'pending_accountant',
                    'received_by_id' => $manager->id,
                    'received_at' => now(),
                ]);

            if ($updated !== 1) {
                throw new \RuntimeException('Failed to transition linked asset to pending_accountant.', 422);
            }
        }

        $this->timelineService->log(
            $fixedAsset,
            TimelineEventType::RECEIVED,
            'Asset received at branch',
            $manager,
        );

        return [
            'session_id' => (string) $session->id,
            'received_count' => 1,
        ];
    }

    private function payloadMatchesReceiveItem(array $payload, ReceiveItem $item): bool
    {
        $fieldsMatch = (string) ($payload['assignedZoneId'] ?? '') === (string) $item->assigned_zone_id
            && (string) ($payload['assetTypeId'] ?? '') === (string) $item->asset_type_id
            && (int) ($payload['assetCount'] ?? 0) === (int) $item->asset_count
            && (int) ($payload['excellentCount'] ?? 0) === (int) $item->excellent_count
            && (int) ($payload['needAttentionCount'] ?? 0) === (int) $item->need_attention_count
            && (int) ($payload['problemCount'] ?? 0) === (int) $item->problem_count;

        if (! $fieldsMatch) {
            return false;
        }

        $uploadedImage = $payload['image'] ?? null;
        if ($uploadedImage instanceof UploadedFile && $uploadedImage->getRealPath() && $item->image_hash !== null) {
            $incomingHash = hash_file('sha256', $uploadedImage->getRealPath());
            if ($incomingHash !== $item->image_hash) {
                return false;
            }
        }

        return true;
    }

    private function confirmTransfer(TransferDisposalItem $item, string $type, array $itemPayload, BranchManager $manager): array
    {
        // Take the asset lock first, in the same order as transfer creation.
        $asset = FixedAsset::query()->whereKey($item->asset_id)->lockForUpdate()->first();
        $item = TransferDisposalItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
        $request = TransferDisposalRequest::query()->whereKey($item->request_id)->lockForUpdate()->first();

        if (! $asset || ! $request || $item->asset_id !== $asset->id) {
            throw new \RuntimeException('Transfer item has no linked asset.');
        }

        if ((string) $request->recipient_branch_id !== (string) $manager->branch_id) {
            throw new \RuntimeException('Only the authorized destination branch may receive this transfer.', 403);
        }

        $sourceBranch = Branch::query()->find($request->branch_id);
        $destinationBranch = Branch::query()->find($request->recipient_branch_id);
        if (! $sourceBranch || ! $destinationBranch
            || (string) $asset->branch_id !== (string) $request->branch_id
            || ! $sourceBranch->asab_company_id
            || ! $sourceBranch->asab_brand_id
            || (string) $sourceBranch->asab_company_id !== (string) $destinationBranch->asab_company_id
            || (string) $sourceBranch->asab_brand_id !== (string) $destinationBranch->asab_brand_id) {
            throw new \RuntimeException('Transfer source, destination, or asset scope is no longer valid.', 409);
        }

        $reqStatus = $request->status?->value ?? $request->status ?? null;
        $itemStatus = $item->status?->value ?? null;

        if ($this->receipts->hasReceiptEvidence($item, $asset)) {
            throw new \RuntimeException('Transfer receipt has already been recorded.', 409);
        }

        $sourceApproval = \Modules\FixedAssets\Models\Timeline::query()
            ->where('timelineable_type', $request->getMorphClass())
            ->where('timelineable_id', (string) $request->id)
            ->where('event_type', TimelineEventType::APPROVED->value)
            ->where('name', 'Transfer approved')
            ->whereNotNull('actor_id')
            ->whereNotNull('occurred_at')
            ->lockForUpdate()
            ->first();
        $itemApprovals = \Modules\FixedAssets\Models\Timeline::query()
            ->where('timelineable_type', $item->getMorphClass())
            ->where('timelineable_id', (string) $item->id)
            ->where('event_type', TimelineEventType::APPROVED->value)
            ->whereNotNull('actor_id')
            ->whereNotNull('occurred_at')
            ->lockForUpdate()
            ->get();
        $destinationApproval = $itemApprovals->first(fn ($timeline) => $timeline->actor_id === $item->dest_decided_by_id
            && $timeline->name === 'Destination branch manager approved item');
        $ownerApproval = $itemApprovals->first(fn ($timeline) => $timeline->actor_id === $item->bo_decided_by_id
            && $timeline->name === 'Approved by brand owner');

        $approvalEvidenceValid = $reqStatus === RequestStatus::APPROVED->value
            && $itemStatus === RequestStatus::APPROVED->value
            && $request->approved_at !== null
            && ! $request->auto_approve
            && $sourceApproval !== null
            && $item->dest_decided_by_id !== null
            && $item->dest_decided_at !== null
            && $sourceApproval->occurred_at >= $request->approved_at
            && $sourceApproval->occurred_at <= $item->dest_decided_at
            && $destinationApproval !== null
            && $item->bo_decided_by_id !== null
            && $item->bo_decided_at !== null
            && $destinationApproval->occurred_at >= $item->dest_decided_at
            && $destinationApproval->occurred_at <= $item->bo_decided_at
            && $ownerApproval !== null
            && $ownerApproval->occurred_at >= $item->bo_decided_at;

        if (! $approvalEvidenceValid) {
            throw new \RuntimeException('Transfer is missing durable source, destination, or owner approval evidence.', 409);
        }

        if ((string) $asset->branch_id === (string) $manager->branch_id) {
            throw new \RuntimeException('Transfer has already been received.', 409);
        }

        $receivedAt = now();
        $session = ReceiveSession::create([
            'recipient_branch_id' => $manager->branch_id,
            'received_by_id' => $manager->id,
            'type' => $type,
            'received_at' => $receivedAt,
        ]);

        $imagePath = $this->storeImage($itemPayload['image'] ?? null);

        $asset->update([
            'branch_id' => $manager->branch_id,
            'zone_id' => $itemPayload['assignedZoneId'],
            'asset_type_id' => $itemPayload['assetTypeId'],
            'assigned_to_type' => BranchManager::class,
            'assigned_to_id' => $manager->id,
            'status' => $this->resolveStatusFromCounts($itemPayload),
            'custody_started_at' => now(),
            'last_updated_at' => now(),
            'image' => $imagePath ?? $asset->image,
        ]);

        // Mirror the approved receipt to the Dashboard's stable ASAB asset row
        // in this same transaction. Mobile and web must continue to share one
        // asset identity after a cross-branch move.
        $asabAssetId = $this->links->asabAssetId($asset);
        if ($asabAssetId !== null) {
            $asabAsset = \Modules\Admin\Models\Asset::withoutGlobalScope('tenant')
                ->whereKey($asabAssetId)->lockForUpdate()->first();
            if (! $asabAsset || (string) $asabAsset->branch_id !== (string) $request->branch_id
                || (string) $asabAsset->company_id !== (string) $sourceBranch->asab_company_id) {
                throw new \RuntimeException('Dashboard asset bridge is missing or outside the approved source scope.', 409);
            }
            $previousCustodianId = $asabAsset->custodian_employee_id;
            $previousCustodianName = $asabAsset->custodian;
            $asabAsset->update([
                'branch_id' => $manager->branch_id,
                'custodian' => $manager->name,
                'custodian_employee_id' => null,
            ]);
            \Modules\Admin\Models\AssetCustodyTransfer::create([
                'company_id' => $asabAsset->company_id,
                'asset_id' => $asabAsset->id,
                'from_employee_id' => $previousCustodianId,
                'to_employee_id' => null,
                'from_branch_id' => $request->branch_id,
                'to_branch_id' => $manager->branch_id,
                'source_transfer_item_id' => $item->id,
                'from_name' => $previousCustodianName,
                'to_name' => $manager->name,
                'reason' => (string) ($item->transfer_reason ?? 'Approved branch transfer'),
                'actor_id' => $manager->id,
                'actor_type' => 'branch_manager',
                'actor_name' => $manager->name,
                'request_key' => $item->id,
                'transferred_at' => $receivedAt,
            ]);
        }

        $item->update([
            // Keep the approved terminal item state so a replay cannot create a
            // second receipt session or move the asset again.
            'status' => RequestStatus::APPROVED->value,
            'received_at' => $receivedAt,
            'received_by_id' => (string) $manager->id,
            'received_branch_id' => (string) $manager->branch_id,
        ]);

        $this->timelineService->log(
            $asset,
            TimelineEventType::RECEIVED,
            TransferReceiptEvidence::LEGACY_EVENT,
            $manager,
            $receivedAt,
        );

        return [
            'session_id' => (string) $session->id,
            'received_count' => 1,
        ];
    }

    private function storeImage(?UploadedFile $image): ?string
    {
        $path = $image instanceof UploadedFile
            ? $image->store('fixed-assets/receipts', 'local')
            : null;

        return $this->pendingImagePath = ($path === false ? null : $path);
    }

    private function resolveStatusFromCounts(array $payload): string
    {
        $problem = (int) ($payload['problemCount'] ?? 0);
        $needAttention = (int) ($payload['needAttentionCount'] ?? 0);

        if ($problem > 0) {
            return AssetStatus::PROBLEM->value;
        }

        if ($needAttention > 0) {
            return AssetStatus::NEED_ATTENTION->value;
        }

        return AssetStatus::EXCELLENT->value;
    }
}
