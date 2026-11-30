<?php

namespace Modules\FixedAssets\Transformers;

use Illuminate\Http\Resources\Json\JsonResource;
use Modules\FixedAssets\Enums\TimelineEventType;
use Modules\FixedAssets\Models\FixedAssetIncident;
use Modules\FixedAssets\Models\Timeline;

class TimelineItemResource extends JsonResource
{
    public function toArray($request): array
    {
        /** @var Timeline $t */
        $t = $this->resource;

        $item = [
            'id' => (string) $t->id,
            'event_type' => $t->event_type?->value ?? '',
            'name' => (string) $t->name,
            'image' => $t->actor_image_path ? asset('storage/'.$t->actor_image_path) : '',
            'occurred_at' => $t->occurred_at?->toIso8601String() ?? '',
        ];

        if ($t->timelineable_type !== FixedAssetIncident::class || $t->event_type === TimelineEventType::SUBMITTED) {
            return $item;
        }

        $incident = $t->timelineable;
        if (! $incident instanceof FixedAssetIncident || $incident->decision !== $t->name) {
            return $item;
        }

        $ar = app()->getLocale() === 'ar';
        $amount = $incident->decision === 'charge' ? $incident->original_value_halalas : 0;
        $label = match ($incident->decision) {
            'charge' => ($ar ? 'تحميل مديونية' : 'Charge employee debt').' ('.sprintf('%d.%02d', intdiv($amount, 100), $amount % 100).($ar ? ' ر.س)' : ' SAR)'),
            'close_without_charge' => $ar ? 'إقفال بدون تحميل' : 'Closed without charge',
            'reject' => $ar ? 'رفض البلاغ' : 'Incident rejected',
        };

        $item['name'] = $label.' · '.$incident->decision_reason;
        $item['decision'] = $incident->decision;
        $item['decision_reason'] = $incident->decision_reason;
        $item['amount_halalas'] = $amount;

        return $item;
    }
}
