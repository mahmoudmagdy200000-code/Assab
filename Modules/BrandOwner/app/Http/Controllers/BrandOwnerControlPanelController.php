<?php

namespace Modules\BrandOwner\Http\Controllers;

use App\Http\Controllers\BaseController;
use Illuminate\Http\JsonResponse;
use Modules\BrandOwner\Models\BrandOwner;
use Modules\BrandOwner\Services\BrandOwnerControlPanelService;

class BrandOwnerControlPanelController extends BaseController
{
    public function __construct(
        private readonly BrandOwnerControlPanelService $service,
    ) {}

    public function index(): JsonResponse
    {
        $actor = auth()->user();

        if (! $actor instanceof BrandOwner) {
            return $this->errorResponse('Only brand owners can access control panel', 403);
        }

        return $this->successResponse(
            $this->service->controlPanel($actor),
            'Control panel retrieved successfully',
        );
    }
}
