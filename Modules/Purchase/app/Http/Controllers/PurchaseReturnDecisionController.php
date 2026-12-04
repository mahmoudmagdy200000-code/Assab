<?php

namespace Modules\Purchase\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Admin\Http\Controllers\AsabController;
use Modules\Purchase\Services\DirectPurchaseReturnService;

class PurchaseReturnDecisionController extends AsabController
{
    public function review(Request $request, string $return, DirectPurchaseReturnService $service): JsonResponse
    {
        return $this->run(fn () => $this->ok($service->review($return, $request->user())));
    }

    public function evidence(Request $request, string $return, DirectPurchaseReturnService $service): JsonResponse
    {
        return $this->run(fn () => $this->ok($service->recordEvidence($return, $request->user(), $request->validate([
            'document_ref' => 'required|string|max:100',
            'lines' => 'required|array|min:1',
            'lines.*.return_item_id' => 'required|uuid|distinct',
            'lines.*.credited_halalas' => 'required|integer|min:0|max:999999999999',
        ]))));
    }

    public function approve(Request $request, string $return, DirectPurchaseReturnService $service): JsonResponse
    {
        return $this->run(fn () => $this->ok($service->decide($return, $request->user(), $request->validate([
            'context_hash' => 'required|string|size:64',
            'purchase_order_item_ids' => 'required|array|min:1',
            'purchase_order_item_ids.*' => 'required|uuid|distinct',
            'reason' => 'required|string|max:1000',
        ]))));
    }
}
