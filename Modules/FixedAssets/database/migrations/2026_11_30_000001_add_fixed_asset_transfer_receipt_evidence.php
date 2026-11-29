<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fixed_asset_transfer_disposal_items', function (Blueprint $table) {
            if (! Schema::hasColumn('fixed_asset_transfer_disposal_items', 'received_at')) {
                $table->timestamp('received_at')->nullable();
            }
            if (! Schema::hasColumn('fixed_asset_transfer_disposal_items', 'received_by_id')) {
                $table->uuid('received_by_id')->nullable()->index();
            }
            if (! Schema::hasColumn('fixed_asset_transfer_disposal_items', 'received_branch_id')) {
                $table->uuid('received_branch_id')->nullable()->index();
            }
        });
    }

    public function down(): void
    {
        Schema::table('fixed_asset_transfer_disposal_items', function (Blueprint $table) {
            if (Schema::hasColumn('fixed_asset_transfer_disposal_items', 'received_by_id')) {
                $table->dropIndex(['received_by_id']);
            }
            if (Schema::hasColumn('fixed_asset_transfer_disposal_items', 'received_branch_id')) {
                $table->dropIndex(['received_branch_id']);
            }
            foreach (['received_at', 'received_by_id', 'received_branch_id'] as $column) {
                if (Schema::hasColumn('fixed_asset_transfer_disposal_items', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
