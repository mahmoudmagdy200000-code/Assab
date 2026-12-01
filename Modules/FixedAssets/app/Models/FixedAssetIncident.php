<?php

namespace Modules\FixedAssets\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class FixedAssetIncident extends Model
{
    use HasUuids;

    protected $fillable = [
        'fixed_asset_id', 'branch_id', 'company_id', 'brand_id', 'employee_id', 'employee_name',
        'recorded_asset_id', 'receipt_item_id', 'original_value_halalas', 'book_value_halalas',
        'reported_by_id', 'kind', 'reason', 'reported_at', 'decision', 'decided_by_id', 'decision_reason', 'decided_at',
    ];

    protected $casts = [
        'original_value_halalas' => 'integer',
        'book_value_halalas' => 'integer',
        'reported_at' => 'datetime',
        'decided_at' => 'datetime',
    ];

    public function asset(): BelongsTo
    {
        return $this->belongsTo(FixedAsset::class, 'fixed_asset_id');
    }

    public function timelines(): MorphMany
    {
        return $this->morphMany(Timeline::class, 'timelineable');
    }
}
