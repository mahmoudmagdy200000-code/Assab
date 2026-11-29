<?php

namespace Modules\Admin\Listeners;

use Illuminate\Support\Facades\DB;
use Modules\Admin\Events\AssetAssignedToBranch;
use Modules\Admin\Models\Asset;
use Modules\FixedAssets\Models\PendingReceipt;
use Modules\Notification\Contracts\NotificationServiceInterface;
use Modules\Notification\Enums\NotificationType;

/**
 * Materialises the mobile receive request (fixed_asset_pending_receipts) and
 * sends the branch manager push notification after durable persistence.
 */
class BridgeAssetToBranchReceipt
{
    public function __construct(
        private readonly NotificationServiceInterface $notifications,
        private readonly \Psr\Log\LoggerInterface $log,
    ) {}

    public function handle(AssetAssignedToBranch $event): void
    {
        $asset = $event->asset;
        $created = $this->createPendingReceiptForAsset($asset);

        if ($created !== null) {
            $this->notifyBranchManager($asset, $created);
        }
    }

    /**
     * Durable, idempotent receipt creation. Must run inside or start a DB
     * transaction; DB exceptions propagate so callers never return 201 without
     * a persisted PendingReceipt.
     */
    public function createPendingReceiptForAsset(Asset $asset): ?PendingReceipt
    {
        if ($asset->branch_id === null || $asset->status !== 'pending_branch') {
            return null;
        }

        return DB::transaction(function () use ($asset) {
            $existing = PendingReceipt::query()
                ->where('asab_asset_id', $asset->id)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return null;
            }

            return PendingReceipt::create([
                'asab_asset_id' => $asset->id,
                'asset_name' => $asset->name,
                'asset_code' => $asset->public_id,
                'recipient_branch_id' => $asset->branch_id,
                'source' => 'finance',
                'status' => 'pending',
            ]);
        });
    }

    public function notifyBranchManager(Asset $asset, PendingReceipt $receipt): void
    {
        try {
            $this->notifications->sendToRole('branch_manager', NotificationType::ASSET_RECEIVE_REQUESTED, [
                'asab_asset_id' => $asset->id,
                'pending_receipt_id' => $receipt->id,
                'branch_id' => $asset->branch_id,
                'asset_name' => $asset->name,
                'public_id' => $asset->public_id,
            ], branchId: $asset->branch_id);
        } catch (\Throwable $e) {
            $this->log->warning('asset-bridge: notification delivery failed after durable receipt creation', [
                'asset_id' => $asset->id,
                'pending_receipt_id' => $receipt->id,
                'branch_id' => $asset->branch_id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
