<?php

namespace Modules\FixedAssets\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Branch\Models\Branch;

class AssetZone extends Model
{
    use HasUuids, SoftDeletes;

    protected $table = 'asset_zones';

    protected $fillable = [
        'name',
        'branch_id',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function hasAssetReferences(): bool
    {
        return $this->assets()->withTrashed()->exists()
            || ReceiveItem::query()->where('assigned_zone_id', $this->id)->exists()
            || HandoverItem::query()->where('zone_id', $this->id)->exists()
            || HandoverZoneApproval::query()->where('zone_id', $this->id)->exists()
            || ReviewAuditRequest::withTrashed()->where('zone_id', $this->id)->exists();
    }

    public function assets(): HasMany
    {
        return $this->hasMany(FixedAsset::class, 'zone_id');
    }
}
