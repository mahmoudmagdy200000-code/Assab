<?php

namespace Modules\FixedAssets\Services;

use Modules\FixedAssets\Models\FixedAsset;
use Modules\FixedAssets\Models\ReceiveItem;

class FixedAssetLinkResolver
{
    public function asabAssetId(FixedAsset $asset): ?string
    {
        if ($asset->asab_asset_id !== null) {
            return $asset->asab_asset_id;
        }

        $links = ReceiveItem::query()
            ->with('pendingReceipt')
            ->where('fixed_asset_id', $asset->id)
            ->whereHas('pendingReceipt', fn ($query) => $query->whereNotNull('asab_asset_id'))
            ->get()
            ->pluck('pendingReceipt.asab_asset_id')
            ->unique()
            ->values();

        return $links->count() === 1 ? $links->first() : null;
    }
}
