<?php

namespace Modules\FixedAssets\Http\Controllers;

use App\Http\Controllers\BaseController;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Modules\FixedAssets\Models\AssetHistoryReport;
use Modules\FixedAssets\Services\AssetHistoryReportService;
use Modules\FixedAssets\Services\AssetHistoryService;
use Modules\FixedAssets\Services\FixedAssetMediaService;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AssetHistoryController extends BaseController
{
    public function __construct(
        private readonly AssetHistoryService $history,
        private readonly AssetHistoryReportService $reportService,
    ) {}

    public function show(string $assetId): JsonResponse
    {
        /** @var \Modules\BranchManagers\Models\BranchManager $manager */
        $manager = auth()->user();

        $asset = $this->history->findForBranch($assetId, $manager->branch_id);
        $payload = $asset
            ? $this->history->buildPayload($asset)
            : $this->history->movementHistoryForFormerBranch($assetId, $manager->branch_id);
        if ($payload === null) {
            return $this->notFoundResponse('Asset not found');
        }

        return $this->successResponse(
            ['data' => $payload],
            'Asset history retrieved successfully',
        );
    }

    public function generateReport(string $assetId): JsonResponse
    {
        /** @var \Modules\BranchManagers\Models\BranchManager $manager */
        $manager = auth()->user();

        $asset = $this->history->findForBranch($assetId, $manager->branch_id);
        if (! $asset) {
            return $this->notFoundResponse('Asset not found');
        }

        $report = $this->reportService->generate($asset, $manager);

        return $this->createdResponse(
            ['data' => $this->reportService->toPayload($report)],
            'Asset history report generated successfully',
        );
    }

    public function downloadReport(string $assetId, string $reportId): StreamedResponse
    {
        /** @var \Modules\BranchManagers\Models\BranchManager $manager */
        $manager = auth()->user();

        $asset = $this->history->findForBranch($assetId, $manager->branch_id);
        abort_unless($asset !== null, 404, 'Asset not found.');

        $report = AssetHistoryReport::query()
            ->where('id', $reportId)
            ->where('asset_id', $asset->id)
            ->where('branch_id', $manager->branch_id)
            ->firstOrFail();

        $diskName = FixedAssetMediaService::resolveDisk($report->path);
        abort_unless($diskName !== null, 404, 'Report file not found.');

        return Storage::disk($diskName)->response(
            $report->path,
            $report->file_name ?: 'asset-history-report.pdf',
            ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'],
        );
    }
}
