<?php

namespace Tests\Concerns;

use Modules\Branch\Models\Branch;
use Modules\BranchManagers\Models\BranchManager;
use Modules\BrandOwner\Models\BrandOwner;
use Modules\BrandOwner\Services\BrandOwnerFixedAssetsTransferService;
use Modules\FixedAssets\Models\AssetType;
use Modules\FixedAssets\Models\AssetZone;
use Modules\FixedAssets\Models\FixedAsset;
use Modules\FixedAssets\Models\TransferDisposalItem;
use Modules\FixedAssets\Services\TransferDisposalService;

trait BuildsFixedAssetsTransfer
{
    use LinksMobileBrandScope;

    private function transferFixture(): array
    {
        [$source, $destination, $third] = Branch::factory()->count(3)->create()->all();
        $owner = BrandOwner::create([
            'name' => 'R3 owner', 'email' => fake()->unique()->safeEmail(),
            'password' => 'test-password', 'is_active' => true, 'status' => 'active',
        ]);
        $brand = $this->linkBrandOwner($owner, $source, $destination, $third);
        [$sender, $receiver, $thirdManager] = array_map(
            fn ($branch) => BranchManager::factory()->create(['branch_id' => $branch->id]),
            [$source, $destination, $third],
        );
        $type = AssetType::create(['name' => 'R3 Equipment', 'is_active' => true]);
        $zone = AssetZone::create(['name' => 'Destination zone', 'branch_id' => $destination->id, 'is_active' => true]);
        $asset = FixedAsset::create([
            'name' => 'R3 asset', 'code' => 'FA-R3-'.fake()->unique()->numerify('########'),
            'branch_id' => $source->id, 'status' => 'excellent', 'value' => '21.00',
        ]);

        return [$asset, $sender, $receiver, $thirdManager, $owner, $brand, [
            'assignedZoneId' => $zone->id, 'assetTypeId' => $type->id,
            'assetCount' => 1, 'excellentCount' => 1,
        ]];
    }

    private function createTransfer(FixedAsset $asset, BranchManager $sender, BranchManager $receiver): TransferDisposalItem
    {
        return app(TransferDisposalService::class)->create([
            'type' => 'transfer_to_branch', 'branchId' => $receiver->branch_id,
            'assets' => [['assetId' => $asset->id, 'transferReason' => 'Relocation']],
        ], $sender)->items()->sole();
    }

    private function approveTransfer(TransferDisposalItem $item, BranchManager $sender, BranchManager $receiver, BrandOwner $owner): void
    {
        $service = app(TransferDisposalService::class);
        $service->approveTransfer($item->request_id, $sender->branch_id, $sender);
        $service->approveTransferItemDest($item->id, $receiver);
        app(BrandOwnerFixedAssetsTransferService::class)->approve($item->id, $owner);
    }
}
