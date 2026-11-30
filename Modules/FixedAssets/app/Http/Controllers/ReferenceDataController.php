<?php

namespace Modules\FixedAssets\Http\Controllers;

use App\Http\Controllers\BaseController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\FixedAssets\Services\AssetZoneService;
use Modules\FixedAssets\Services\ReferenceDataService;
use Modules\FixedAssets\Transformers\AssetSearchItemResource;
use Modules\FixedAssets\Transformers\BranchResource;
use Modules\FixedAssets\Transformers\ResponsibleEmployeeResource;
use Modules\FixedAssets\Transformers\TypeResource;
use Modules\FixedAssets\Transformers\ZoneResource;

class ReferenceDataController extends BaseController
{
    public function __construct(
        private readonly ReferenceDataService $service,
        private readonly AssetZoneService $zoneService,
    ) {}

    public function zones(): JsonResponse
    {
        /** @var \Modules\BranchManagers\Models\BranchManager $manager */
        $manager = auth()->user();
        $inventory = $this->service->zoneInventory($manager->branch_id);

        return $this->successResponse([
            'data' => ZoneResource::collection($inventory['zones'])->resolve(),
            'assetCounts' => $inventory['assetCounts'],
        ], 'Zones retrieved successfully');
    }

    public function storeZone(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:255']]);
        $zone = $this->zoneService->create($request->user()->branch_id, $data['name']);

        return $this->createdResponse((new ZoneResource($zone))->resolve($request), 'Zone added successfully');
    }

    public function renameZone(Request $request, string $zoneId): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:255']]);
        $zone = $this->zoneService->rename($request->user()->branch_id, $zoneId, $data['name']);

        return $this->updatedResponse((new ZoneResource($zone))->resolve($request), 'Zone updated successfully');
    }

    public function deleteZone(Request $request, string $zoneId): JsonResponse
    {
        if (! $this->zoneService->delete($request->user()->branch_id, $zoneId)) {
            return $this->errorResponse('This zone is referenced by assets and cannot be deleted.', 409);
        }

        return $this->successResponse(null, 'Zone deleted successfully');
    }

    public function types(): JsonResponse
    {
        $types = $this->service->types();

        return $this->successResponse(
            ['data' => TypeResource::collection($types)->resolve()],
            'Asset types retrieved successfully',
        );
    }

    public function employees(): JsonResponse
    {
        /** @var \Modules\BranchManagers\Models\BranchManager $manager */
        $manager = auth()->user();
        $employees = $this->service->employees($manager->branch_id);

        return $this->successResponse(
            ['data' => ResponsibleEmployeeResource::collection($employees)->resolve()],
            'Employees retrieved successfully',
        );
    }

    public function branches(): JsonResponse
    {
        /** @var \Modules\BranchManagers\Models\BranchManager $manager */
        $manager = auth()->user();
        $branches = $this->service->branches($manager->branch_id);

        return $this->successResponse(
            ['data' => BranchResource::collection($branches)->resolve()],
            'Branches retrieved successfully',
        );
    }

    public function assets(Request $request): JsonResponse
    {
        /** @var \Modules\BranchManagers\Models\BranchManager $manager */
        $manager = auth()->user();
        $assets = $this->service->assets(
            $manager->branch_id,
            $request->query('search'),
        );

        return $this->successResponse(
            ['data' => AssetSearchItemResource::collection($assets)->resolve()],
            'Assets retrieved successfully',
        );
    }
}
