<?php

namespace Modules\Admin\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Modules\FixedAssets\Models\Timeline;
use Modules\Admin\Models\Concerns\BelongsToTenant;

class Asset extends Model
{
    use BelongsToTenant, HasUuids, SoftDeletes;

    public const DOCUMENTED_ORIGINAL_VALUE_SQL = 'CASE WHEN original_value_documented = 1 OR original_value_documented IS NULL THEN cost END';

    protected $table = 'asab_assets';

    protected $fillable = [
        'company_id', 'public_id', 'name', 'category', 'branch_id', 'zone', 'cost', 'original_value_documented', 'book_value',
        'useful_life_months', 'case_type', 'status', 'inv_num', 'serial', 'submitted_by_id',
        'custodian', 'custodian_employee_id', 'purchased_at', 'notes', 'quantity', 'qty_excellent', 'qty_maintenance', 'qty_problem',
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

    /** A missing value stays unknown even when a historical flag is set. */
    public function documentedOriginalValueHalalas(): ?int
    {
        return $this->original_value_documented === false ? null : $this->cost;
    }

    public function custodyTransfers(): HasMany
    {
        return $this->hasMany(AssetCustodyTransfer::class, 'asset_id')->orderBy('transferred_at');
    }

    public function timelines(): MorphMany
    {
        return $this->morphMany(Timeline::class, 'timelineable');
    }

    /**
     * Ensure finance-origin assets have a persisted branch receipt relationship
     * before administrative confirmation (FR-06). Branch-origin uploads skip this check.
     */
    public function assertHasVerifiedBranchReceiptForConfirmation(): void
    {
        if (in_array($this->case_type, ['branch_upload', 'brand_upload'], true)) {
            return;
        }

        $pending = \Modules\FixedAssets\Models\PendingReceipt::query()
            ->where('asab_asset_id', $this->id)
            ->where('recipient_branch_id', $this->branch_id)
            ->where('status', 'received')
            ->whereNotNull('received_at')
            ->first();

        $item = $pending === null
            ? null
            : \Modules\FixedAssets\Models\ReceiveItem::query()
                ->where('pending_receipt_id', $pending->id)
                ->whereNotNull('fixed_asset_id')
                ->first();

        $session = $item === null
            ? null
            : \Modules\FixedAssets\Models\ReceiveSession::query()
                ->whereKey($item->receive_session_id)
                ->where('recipient_branch_id', $this->branch_id)
                ->whereNotNull('received_at')
                ->first();

        $fixedAsset = $item === null
            ? null
            : \Modules\FixedAssets\Models\FixedAsset::query()
                ->whereKey($item->fixed_asset_id)
                ->where('branch_id', $this->branch_id)
                ->where(function ($query) {
                    // Historical receipts are authoritatively linked through
                    // ReceiveItem -> PendingReceipt -> asab_asset_id. New rows
                    // may additionally carry the direct bridge, which must agree.
                    $query->whereNull('asab_asset_id')->orWhere('asab_asset_id', $this->id);
                })
                ->first();

        $actorIsValid = $session !== null
            && $this->received_by_id !== null
            && (string) $session->received_by_id === (string) $this->received_by_id
            && \Modules\BranchManagers\Models\BranchManager::query()
                ->whereKey($session->received_by_id)
                ->where('branch_id', $this->branch_id)
                ->exists();

        if ($pending === null || $item === null || $session === null || $fixedAsset === null
            || ! $actorIsValid || $this->received_at === null) {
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
