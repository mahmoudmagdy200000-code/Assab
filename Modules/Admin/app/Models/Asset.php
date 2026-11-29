<?php

namespace Modules\Admin\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Admin\Models\Concerns\BelongsToTenant;

class Asset extends Model
{
    use BelongsToTenant, HasUuids, SoftDeletes;

    protected $table = 'asab_assets';

    protected $fillable = [
        'company_id', 'public_id', 'name', 'category', 'branch_id', 'zone', 'cost', 'original_value_documented', 'book_value',
        'useful_life_months', 'case_type', 'status', 'inv_num', 'serial', 'submitted_by_id',
        'custodian', 'purchased_at', 'notes', 'quantity', 'qty_excellent', 'qty_maintenance', 'qty_problem',
        'received_by_id', 'received_at', 'received_note',
    ];

    protected $casts = [
        'cost' => 'integer',
        'original_value_documented' => 'boolean',
        'book_value' => 'integer',
        'useful_life_months' => 'integer',
        'purchased_at' => 'datetime',
        'quantity' => 'integer',
        'qty_excellent' => 'integer',
        'qty_maintenance' => 'integer',
        'qty_problem' => 'integer',
        'received_at' => 'datetime',
    ];

    /**
     * Ensure finance-origin assets have a persisted branch receipt relationship
     * before administrative confirmation (FR-06). Branch-origin uploads skip this check.
     */
    public function assertHasVerifiedBranchReceiptForConfirmation(): void
    {
        if (in_array($this->case_type, ['branch_upload', 'brand_upload'], true)) {
            return;
        }

        $hasReceivedPending = \Modules\FixedAssets\Models\PendingReceipt::query()
            ->where('asab_asset_id', $this->id)
            ->where('status', 'received')
            ->whereNotNull('received_at')
            ->exists();

        $hasReceiveItem = \Modules\FixedAssets\Models\ReceiveItem::query()
            ->whereHas('pendingReceipt', fn ($q) => $q
                ->where('asab_asset_id', $this->id)
                ->where('status', 'received')
                ->whereNotNull('received_at'))
            ->exists();

        $hasFixedAsset = \Modules\FixedAssets\Models\FixedAsset::query()
            ->where('asab_asset_id', $this->id)
            ->exists();

        if (! $hasReceivedPending || ! $hasReceiveItem || ! $hasFixedAsset || $this->received_by_id === null || $this->received_at === null) {
            throw new \Modules\Admin\Exceptions\AsabException(
                'RECEIPT_VERIFICATION_REQUIRED',
                'Finance-origin asset cannot be confirmed without a verified branch receipt record (FR-06).',
                'لا يمكن تأكيد أصل مسجل من المالية بدون سجل استلام فعلي موثق من الفرع.',
                422,
                ['assetId' => $this->id, 'status' => $this->status, 'caseType' => $this->case_type],
            );
        }
    }
}
