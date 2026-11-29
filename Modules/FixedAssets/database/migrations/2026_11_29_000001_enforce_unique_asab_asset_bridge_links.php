<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $dupReceipts = DB::table('fixed_asset_pending_receipts')
            ->select('asab_asset_id', DB::raw('COUNT(*) as cnt'))
            ->whereNotNull('asab_asset_id')
            ->whereNull('deleted_at')
            ->groupBy('asab_asset_id')
            ->having('cnt', '>', 1)
            ->pluck('asab_asset_id')
            ->all();

        if ($dupReceipts !== []) {
            throw new \RuntimeException(
                'Cannot add unique constraint on fixed_asset_pending_receipts.asab_asset_id; duplicate non-null values exist: '
                .implode(', ', $dupReceipts)
            );
        }

        $dupItems = DB::table('fixed_asset_receive_items')
            ->select('pending_receipt_id', DB::raw('COUNT(*) as cnt'))
            ->whereNotNull('pending_receipt_id')
            ->groupBy('pending_receipt_id')
            ->having('cnt', '>', 1)
            ->pluck('pending_receipt_id')
            ->all();

        if ($dupItems !== []) {
            throw new \RuntimeException(
                'Cannot add unique constraint on fixed_asset_receive_items.pending_receipt_id; duplicate non-null values exist: '
                .implode(', ', $dupItems)
            );
        }

        Schema::table('fixed_asset_pending_receipts', function (Blueprint $table) {
            $table->unique('asab_asset_id', 'fixed_asset_pending_receipts_asab_asset_id_unique');
        });

        Schema::table('fixed_asset_receive_items', function (Blueprint $table) {
            $table->unique('pending_receipt_id', 'fixed_asset_receive_items_pending_receipt_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('fixed_asset_receive_items', function (Blueprint $table) {
            $table->dropUnique('fixed_asset_receive_items_pending_receipt_id_unique');
        });

        Schema::table('fixed_asset_pending_receipts', function (Blueprint $table) {
            $table->dropUnique('fixed_asset_pending_receipts_asab_asset_id_unique');
        });
    }
};
