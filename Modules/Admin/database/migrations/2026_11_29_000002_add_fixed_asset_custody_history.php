<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('asab_assets', 'custodian_employee_id')) {
            Schema::table('asab_assets', function (Blueprint $table) {
                $table->uuid('custodian_employee_id')->nullable()->index();
            });
        }

        if (! Schema::hasTable('asab_asset_custody_transfers')) {
            Schema::create('asab_asset_custody_transfers', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('company_id')->index();
                $table->uuid('asset_id')->index();
                $table->uuid('from_employee_id')->nullable()->index();
                $table->uuid('to_employee_id')->nullable()->index();
                $table->uuid('from_branch_id')->nullable()->index();
                $table->uuid('to_branch_id')->nullable()->index();
                $table->uuid('source_transfer_item_id')->nullable()->unique('asset_custody_source_transfer_uq');
                $table->string('from_name', 200)->nullable();
                $table->string('to_name', 200);
                $table->text('reason');
                $table->uuid('actor_id')->index();
                $table->string('actor_type', 32);
                $table->string('actor_name', 200)->nullable();
                $table->uuid('request_key');
                $table->timestamp('transferred_at');
                $table->timestamps();
                $table->unique(['company_id', 'request_key'], 'asset_custody_request_key_uq');
                $table->index(['asset_id', 'transferred_at'], 'asset_custody_asset_time_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('asab_asset_custody_transfers');
        if (Schema::hasColumn('asab_assets', 'custodian_employee_id')) {
            Schema::table('asab_assets', function (Blueprint $table) {
                $table->dropIndex(['custodian_employee_id']);
                $table->dropColumn('custodian_employee_id');
            });
        }
    }
};
