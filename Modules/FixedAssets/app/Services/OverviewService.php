<?php

namespace Modules\FixedAssets\Services;

use Illuminate\Support\Facades\DB;
use Modules\BranchManagers\Models\BranchManager;
use Modules\FixedAssets\Enums\AssetStatus;
use Modules\FixedAssets\Enums\RecipientInspectionResult;
use Modules\FixedAssets\Models\FixedAsset;
use Modules\FixedAssets\Models\Handover;

class OverviewService
{
    public function __construct(
        private readonly HandoverService $handoverService,
        private readonly HandoverRecipientResolver $recipientResolver,
    ) {}

    public function stats(BranchManager $manager): array
    {
        $rows = FixedAsset::query()
            ->where('branch_id', $manager->branch_id)
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->toArray();

        $excellent = (int) ($rows[AssetStatus::EXCELLENT->value] ?? 0);
        $needAttention = (int) ($rows[AssetStatus::NEED_ATTENTION->value] ?? 0);
        $problem = (int) ($rows[AssetStatus::PROBLEM->value] ?? 0);
        $total = $excellent + $needAttention + $problem;

        $handover = Handover::query()->forManager($manager)->latest('started_at')->latest()->first();
        $handoverPayload = null;
        $rejectedAssets = [];

        if ($handover) {
            $recipient = $handover->recipient()->first();
            $type = $handover->isSender($manager) ? 'sender' : 'receiver';

            $handoverPayload = [
                'id' => (string) $handover->id,
                'status' => $handover->status?->value,
                'type' => $type,
                'recipientName' => $this->recipientResolver->displayName($recipient),
            ];

            $problemItems = $handover->items()
                ->where('recipient_inspection', RecipientInspectionResult::PROBLEM->value)
                ->orderBy('asset_name_snapshot')
                ->get();

            foreach ($problemItems as $item) {
                $rejectedAssets[] = [
                    'id' => (string) $item->asset_id,
                    'name' => (string) $item->asset_name_snapshot,
                    'code' => (string) $item->asset_code_snapshot,
                    'zoneName' => (string) ($item->zone_name_snapshot ?? ''),
                    'imageUrl' => $item->asset_image_snapshot ? FixedAssetMediaService::signedUrl($item->asset_image_snapshot) : '',
                    'assetType' => (string) ($item->asset_type_name_snapshot ?? ''),
                    'age' => $this->handoverService->ageLabel($item->acquired_at_snapshot),
                    'handoverDescription' => (string) ($item->recipient_note ?? ''),
                ];
            }
        }

        return [
            'handover' => $handoverPayload,
            'rejectedAssets' => $rejectedAssets,
            'totalAssets' => $total,
            'totalAssetsExcellent' => $excellent,
            'totalAssetsMaintenance' => $needAttention,
            'totalAssetsProblem' => $problem,
        ];
    }
}
