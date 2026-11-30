<?php

namespace Modules\FixedAssets\Transformers;

use Illuminate\Http\Resources\Json\JsonResource;

class FixedAssetIncidentResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'asset_id' => $this->fixed_asset_id,
            'recorded_asset_id' => $this->recorded_asset_id,
            'original_value_halalas' => $this->original_value_halalas,
            'book_value_halalas' => $this->book_value_halalas,
            'employee_id' => $this->employee_id,
            'employee_name' => $this->employee_name,
            'kind' => $this->kind,
            'reason' => $this->reason,
            'reported_at' => $this->reported_at->toIso8601String(),
            'decision' => $this->decision,
            'decision_reason' => $this->decision_reason,
            'decided_at' => $this->decided_at?->toIso8601String(),
            'can_charge' => $this->decision === null && $this->employee_id !== null && $this->original_value_halalas > 0,
        ];
    }
}
