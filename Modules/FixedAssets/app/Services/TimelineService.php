<?php

namespace Modules\FixedAssets\Services;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Modules\FixedAssets\Enums\TimelineEventType;
use Modules\FixedAssets\Models\Timeline;

class TimelineService
{
    public function log(
        Model $subject,
        TimelineEventType $eventType,
        string $name,
        ?Model $actor = null,
        ?DateTimeInterface $occurredAt = null,
    ): Timeline {
        return Timeline::create([
            'timelineable_type' => $subject->getMorphClass(),
            'timelineable_id' => $subject->getKey(),
            'event_type' => $eventType->value,
            'name' => $name,
            'actor_image_path' => $actor?->image,
            'actor_id' => $actor?->getKey(),
            'occurred_at' => $occurredAt ?? now(),
        ]);
    }
}
