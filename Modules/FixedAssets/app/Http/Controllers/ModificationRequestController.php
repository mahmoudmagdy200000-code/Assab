<?php

namespace Modules\FixedAssets\Http\Controllers;

use App\Http\Controllers\BaseController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Modules\Branch\Models\Branch;
use Modules\FixedAssets\Models\FixedAsset;
use Modules\FixedAssets\Http\Requests\ModifyAssetStatusRequest;
use Modules\FixedAssets\Services\ModificationRequestService;
use Modules\FixedAssets\Services\FixedAssetIncidentService;
use Modules\FixedAssets\Transformers\ModificationDetailsResource;
use Modules\FixedAssets\Transformers\ModificationRequestListItemResource;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ModificationRequestController extends BaseController
{
    public function __construct(
        private readonly ModificationRequestService $service,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var \Modules\BranchManagers\Models\BranchManager $manager */
        $manager = auth()->user();
        $page = (int) $request->query('page', 1);

        $paginator = $this->service->paginate($manager->branch_id, max($page, 1));

        return $this->successResponse(
            [
                'data' => ModificationRequestListItemResource::collection($paginator->getCollection())->resolve(),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'total' => $paginator->total(),
                ],
            ],
            'Modification requests retrieved successfully',
        );
    }

    public function store(ModifyAssetStatusRequest $request): JsonResponse
    {
        /** @var \Modules\BranchManagers\Models\BranchManager $manager */
        $manager = auth()->user();

        $payload = $request->validated();
        $attachment = $request->file('attachment');

        $modification = $this->service->create($payload, $attachment, $manager);

        return $this->createdResponse(
            [
                'id' => (string) $modification->id,
                'incident_id' => $modification->incident_id,
                'status' => $modification->status?->value ?? '',
            ],
            'Modification request submitted',
        );
    }

    public function show(string $requestId): JsonResponse
    {
        /** @var \Modules\BranchManagers\Models\BranchManager $manager */
        $manager = auth()->user();
        $modification = $this->service->findForBranch($requestId, $manager->branch_id);

        if (! $modification) {
            return $this->notFoundResponse('Modification request not found');
        }

        return $this->successResponse(
            (new ModificationDetailsResource($modification))->toArray(request()),
            'Modification details retrieved successfully',
        );
    }

    public function incidents(string $assetId, FixedAssetIncidentService $incidents): JsonResponse
    {
        $branch = Branch::query()->findOrFail(auth()->user()->branch_id);
        $asset = FixedAsset::query()->where('branch_id', $branch->id)->findOrFail($assetId);
        $records = $incidents->branchAssetIncidents($asset->id, $branch)->limit(50)
            ->get(['id', 'kind', 'reason', 'reported_at', 'decision']);

        return $this->successResponse($records->map(fn ($record) => [
            'id' => $record->id,
            'kind' => $record->kind,
            'reason' => $record->reason,
            'reported_at' => $record->reported_at->toIso8601String(),
            'decision' => $record->decision,
        ])->all());
    }

    public function evidence(string $requestId): StreamedResponse
    {
        $record = $this->service->findForBranch($requestId, auth()->user()->branch_id);
        $path = $record?->attachment?->path;
        $diskName = \Modules\FixedAssets\Services\FixedAssetMediaService::resolveDisk($path);
        abort_unless($path && $diskName !== null, 404);

        return Storage::disk($diskName)->response($path, null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
