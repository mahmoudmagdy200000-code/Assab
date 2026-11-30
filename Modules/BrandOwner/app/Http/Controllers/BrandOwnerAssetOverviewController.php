<?php

namespace Modules\BrandOwner\Http\Controllers;

use App\Http\Controllers\BaseController;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Modules\BrandOwner\Models\BrandOwner;
use Modules\BrandOwner\Services\BrandOwnerAssetOverviewService;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BrandOwnerAssetOverviewController extends BaseController
{
    public function __construct(
        private readonly BrandOwnerAssetOverviewService $service,
    ) {}

    public function index(): JsonResponse
    {
        $actor = $this->requireBrandOwner();

        return $this->successResponse(
            $this->service->overview($actor),
            'Asset overview retrieved successfully',
        );
    }

    public function performanceSummary(): JsonResponse
    {
        $actor = $this->requireBrandOwner();

        return $this->successResponse(
            $this->service->performanceSummary($actor),
            'Performance summary retrieved successfully',
        );
    }

    public function branchDetails(string $branchId): JsonResponse
    {
        $actor = $this->requireBrandOwner();

        try {
            $data = $this->service->branchDetails($branchId, $actor);
        } catch (ModelNotFoundException $e) {
            return $this->notFoundResponse($e->getMessage() ?: "Branch not found: {$branchId}");
        }

        return $this->successResponse($data, 'Branch details retrieved successfully');
    }

    public function export(Request $request): JsonResponse
    {
        $actor = $this->requireBrandOwner();

        $validated = $request->validate([
            'branch_id' => ['required', 'string'],
            'format' => ['required', 'string'],
        ]);

        try {
            $data = $this->service->exportReport($validated['branch_id'], $validated['format'], $actor);
        } catch (ModelNotFoundException $e) {
            return $this->notFoundResponse($e->getMessage() ?: "Branch not found: {$validated['branch_id']}");
        }

        return $this->successResponse($data, 'Report exported successfully');
    }

    public function downloadExport(string $branchId, string $file): StreamedResponse
    {
        $actor = $this->requireBrandOwner();

        try {
            $resolved = $this->service->resolveDownload($branchId, $file, $actor);
        } catch (ModelNotFoundException) {
            abort(404, 'Report not found.');
        }

        return Storage::disk($resolved['disk'])->response(
            $resolved['path'],
            $resolved['file_name'],
            ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'],
        );
    }

    private function requireBrandOwner(): BrandOwner
    {
        $actor = auth()->user();
        abort_unless($actor instanceof BrandOwner, 403, 'Brand owner role required.');

        return $actor;
    }
}
