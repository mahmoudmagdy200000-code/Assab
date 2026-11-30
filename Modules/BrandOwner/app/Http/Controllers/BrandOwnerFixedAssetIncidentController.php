<?php

namespace Modules\BrandOwner\Http\Controllers;

use App\Http\Controllers\BaseController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Modules\Admin\Exceptions\AsabException;
use Modules\BrandOwner\Models\BrandOwner;
use Modules\BrandOwner\Services\BrandOwnerFixedAssetsHandoverReportService;
use Modules\BrandOwner\Services\BrandOwnerFixedAssetsModificationService;
use Modules\FixedAssets\Services\FixedAssetIncidentService;
use Modules\FixedAssets\Transformers\FixedAssetIncidentResource;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BrandOwnerFixedAssetIncidentController extends BaseController
{
    public function __construct(
        private readonly FixedAssetIncidentService $incidents,
        private readonly BrandOwnerFixedAssetsModificationService $modifications,
        private readonly BrandOwnerFixedAssetsHandoverReportService $handovers,
    ) {}

    public function decide(Request $request, string $source, string $id): JsonResponse
    {
        $report = $this->report($source, $id);
        abort_unless($report->incident_id, 404);
        $data = $request->validate([
            'decision' => ['required', 'in:charge,close_without_charge,reject'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $incident = $source === 'modification'
                ? $this->modifications->decideIncident($id, $request->user(), $data['decision'], $data['reason'])
                : $this->incidents->decide($report->incident_id, $request->user(), $data['decision'], $data['reason']);
        } catch (AsabException $e) {
            return $this->errorResponse(
                $e->getMessage(),
                $e->status,
                ['code' => $e->errorCode, 'messageAr' => $e->messageAr],
            );
        }

        return $this->successResponse((new FixedAssetIncidentResource($incident))->resolve($request), 'Incident decision recorded');
    }

    public function evidence(string $source, string $id): StreamedResponse
    {
        $report = $this->report($source, $id);
        $path = $source === 'modification' ? $report->attachment?->path : $report->handoverItem?->recipient_photo_path;
        $disk = Storage::disk($source === 'modification'
            ? ($report->incident_id ? 'local' : 'public')
            : ($report->handoverItem?->evidenceDisk() ?? 'local'));
        abort_unless($path && $disk->exists($path), 404);

        return $disk->response($path, null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function report(string $source, string $id)
    {
        $owner = auth()->user();
        abort_unless($owner instanceof BrandOwner, 403);

        return match ($source) {
            'modification' => $this->modifications->find($id, $owner),
            'handover-reports' => $this->handovers->find($id, $owner),
        };
    }
}
