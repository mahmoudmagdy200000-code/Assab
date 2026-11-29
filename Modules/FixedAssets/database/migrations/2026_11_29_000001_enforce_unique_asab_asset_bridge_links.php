<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Precheck ALL rows (including soft-deleted) because the DB unique index
        // applies to every non-null row regardless of deleted_at.
        $dupReceipts = DB::table('fixed_asset_pending_receipts')
            ->select('asab_asset_id', DB::raw('COUNT(*) as cnt'))
            ->whereNotNull('asab_asset_id')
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

        if (Schema::hasColumn('fixed_assets', 'asab_asset_id')) {
            $dupFixed = DB::table('fixed_assets')
                ->select('asab_asset_id', DB::raw('COUNT(*) as cnt'))
                ->whereNotNull('asab_asset_id')
                ->groupBy('asab_asset_id')
                ->having('cnt', '>', 1)
                ->pluck('asab_asset_id')
                ->all();

            if ($dupFixed !== []) {
                throw new \RuntimeException(
                    'Cannot add unique constraint on fixed_assets.asab_asset_id; duplicate non-null values exist: '
                    .implode(', ', $dupFixed)
                );
            }
        }

        Schema::table('fixed_asset_pending_receipts', function (Blueprint $table) {
            $table->unique('asab_asset_id', 'fixed_asset_pending_receipts_asab_asset_id_unique');
        });

        Schema::table('fixed_asset_receive_items', function (Blueprint $table) {
            if (! Schema::hasColumn('fixed_asset_receive_items', 'image_hash')) {
                $table->string('image_hash', 64)->nullable()->after('image_path');
            }
            $table->unique('pending_receipt_id', 'fixed_asset_receive_items_pending_receipt_id_unique');
        });

        Schema::table('fixed_assets', function (Blueprint $table) {
            if (! Schema::hasColumn('fixed_assets', 'asab_asset_id')) {
                $table->uuid('asab_asset_id')->nullable()->after('id');
            }
            $table->unique('asab_asset_id', 'fixed_assets_asab_asset_id_unique');
        });

        Schema::table('asab_assets', function (Blueprint $table) {
            if (! Schema::hasColumn('asab_assets', 'original_value_documented')) {
                $table->boolean('original_value_documented')->nullable()->after('cost');
            }
        });
    }

    public function down(): void
    {
        Schema::table('asab_assets', function (Blueprint $table) {
            if (Schema::hasColumn('asab_assets', 'original_value_documented')) {
                $table->dropColumn('original_value_documented');
            }
        });

        Schema::table('fixed_assets', function (Blueprint $table) {
            if (Schema::hasIndex('fixed_assets', 'fixed_assets_asab_asset_id_unique')) {
                $table->dropUnique('fixed_assets_asab_asset_id_unique');
            }
            if (Schema::hasColumn('fixed_assets', 'asab_asset_id')) {
                $table->dropColumn('asab_asset_id');
            }
        });

        Schema::table('fixed_asset_receive_items', function (Blueprint $table) {
            if (Schema::hasIndex('fixed_asset_receive_items', 'fixed_asset_receive_items_pending_receipt_id_unique')) {
                $table->dropUnique('fixed_asset_receive_items_pending_receipt_id_unique');
            }
            if (Schema::hasColumn('fixed_asset_receive_items', 'image_hash')) {
                $table->dropColumn('image_hash');
            }
        });

        Schema::table('fixed_asset_pending_receipts', function (Blueprint $table) {
            if (Schema::hasIndex('fixed_asset_pending_receipts', 'fixed_asset_pending_receipts_asab_asset_id_unique')) {
                $table->dropUnique('fixed_asset_pending_receipts_asab_asset_id_unique');
            }
        });
    }
};
