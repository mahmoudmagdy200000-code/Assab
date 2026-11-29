<?php

namespace Modules\Admin\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AssetCustodyTransfer extends Model
{
    use HasUuids;

    protected $table = 'asab_asset_custody_transfers';

    protected $fillable = [
        'company_id', 'asset_id', 'from_employee_id', 'to_employee_id', 'from_branch_id', 'to_branch_id', 'source_transfer_item_id',
        'from_name', 'to_name', 'reason', 'actor_id', 'actor_type', 'actor_name', 'request_key', 'transferred_at',
    ];

    protected $casts = ['transferred_at' => 'datetime'];
}
