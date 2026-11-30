<?php

namespace Modules\BrandOwner\Services;

use Modules\Admin\Services\MobileBranchScopeService;
use Modules\Branch\Models\Branch;
use Modules\BrandOwner\Models\BrandOwner;
use Modules\FixedAssets\Enums\AssetStatus;
use Modules\FixedAssets\Models\FixedAsset;

class BrandOwnerControlPanelService
{
    public function __construct(
        private readonly MobileBranchScopeService $branchScope,
    ) {}

    public function controlPanel(?BrandOwner $actor = null): array
    {
        $branchIds = $actor
            ? $this->branchScope->visibleBranchIds($actor)
            : [];

        return [
            'strategic_overview' => $this->strategicOverview($branchIds),
            'branch_performance' => $this->branchPerformance($branchIds),
            'executive_summary' => $this->executiveSummary($branchIds),
        ];
    }

    private function strategicOverview(array $branchIds): array
    {
        $total = FixedAsset::query()->whereIn('branch_id', $branchIds)->count();
        $excellent = FixedAsset::query()
            ->whereIn('branch_id', $branchIds)
            ->where('status', AssetStatus::EXCELLENT->value)
            ->count();
        $excellentPercent = $total > 0 ? (int) round(($excellent / $total) * 100) : 0;

        $branchesCount = Branch::query()->whereIn('id', $branchIds)->count();
        $totalValue = (float) FixedAsset::query()->whereIn('branch_id', $branchIds)->sum('value');
        $problemCount = FixedAsset::query()
            ->whereIn('branch_id', $branchIds)
            ->where('status', AssetStatus::PROBLEM->value)
            ->count();

        return [
            'total_chain_assets' => $total,
            'excellent_status' => $excellentPercent.'%',
            'branches_count' => $branchesCount,
            'total_investment' => $this->formatInvestment($totalValue),
            'critical_value_impact' => $problemCount > 0 ? 'Warning' : 'Stable',
        ];
    }

    private function branchPerformance(array $branchIds): array
    {
        $items = Branch::query()
            ->whereIn('id', $branchIds)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(function (Branch $b) {
                $total = FixedAsset::query()->where('branch_id', $b->id)->count();
                $excellent = FixedAsset::query()
                    ->where('branch_id', $b->id)
                    ->where('status', AssetStatus::EXCELLENT->value)
                    ->count();
                $percent = $total > 0 ? (int) round(($excellent / $total) * 100) : 0;

                return [
                    'name' => (string) ($b->name ?? ''),
                    'percentage' => $percent.'%',
                    'status' => $this->statusLabel($percent),
                ];
            })
            ->all();

        return ['items' => $items];
    }

    private function executiveSummary(array $branchIds): array
    {
        $total = FixedAsset::query()->whereIn('branch_id', $branchIds)->count();
        $withImage = FixedAsset::query()
            ->whereIn('branch_id', $branchIds)
            ->whereNotNull('image')
            ->where('image', '!=', '')
            ->count();
        $photoAccuracy = $total > 0 ? (int) round(($withImage / $total) * 100) : 0;

        $branchesCount = Branch::query()->whereIn('id', $branchIds)->count();
        $branchesWithAssets = FixedAsset::query()
            ->whereIn('branch_id', $branchIds)
            ->distinct('branch_id')
            ->count('branch_id');

        return [
            'photo_accuracy' => $photoAccuracy.'%',
            'audit_completion' => "{$branchesWithAssets} of {$branchesCount} Branches",
        ];
    }

    private function statusLabel(int $percent): string
    {
        return match (true) {
            $percent >= 97 => 'Ideal',
            $percent >= 92 => 'Excellent',
            $percent >= 88 => 'Good',
            default => 'Needs Improvement',
        };
    }

    private function formatInvestment(float $value): string
    {
        if ($value >= 1_000_000) {
            return number_format($value / 1_000_000, 1).'M';
        }

        if ($value >= 1_000) {
            return number_format($value / 1_000, 1).'K';
        }

        return (string) (int) $value;
    }
}
