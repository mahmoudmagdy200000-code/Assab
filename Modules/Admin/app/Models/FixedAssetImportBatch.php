<?php

namespace Modules\Admin\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class FixedAssetImportBatch extends Model
{
    use HasUuids;

    protected $table = 'asab_fixed_asset_import_batches';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'rows' => 'array',
            'result' => 'array',
            'confirmed_at' => 'datetime',
        ];
    }
}
