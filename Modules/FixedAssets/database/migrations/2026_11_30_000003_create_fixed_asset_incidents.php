<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixed_asset_incidents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('fixed_asset_id');
            $table->uuid('branch_id');
            $table->uuid('company_id');
            $table->uuid('brand_id');
            $table->uuid('employee_id')->nullable();
            $table->string('employee_name')->nullable();
            $table->uuid('recorded_asset_id')->nullable();
            $table->uuid('receipt_item_id')->nullable();
            $table->unsignedBigInteger('original_value_halalas')->nullable();
            $table->bigInteger('book_value_halalas')->nullable();
            $table->uuid('reported_by_id');
            $table->string('kind', 12);
            $table->text('reason');
            $table->timestamp('reported_at');
            $table->string('decision', 24)->nullable();
            $table->uuid('decided_by_id')->nullable();
            $table->text('decision_reason')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['branch_id', 'fixed_asset_id']);
        });

        foreach (['fixed_asset_modification_requests', 'fixed_asset_major_discrepancy_requests', 'fixed_asset_handover_items'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignUuid('incident_id')->nullable()->constrained('fixed_asset_incidents');
            });
        }

        Schema::table('asab_employee_movements', function (Blueprint $table) {
            $table->foreignUuid('fixed_asset_incident_id')->nullable()->constrained('fixed_asset_incidents');
            $table->unique('fixed_asset_incident_id', 'employee_movement_fixed_asset_incident_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('fixed_asset_incidents')->exists()) {
            throw new RuntimeException('Rolling back would remove fixed asset incident and ledger evidence.');
        }

        Schema::table('asab_employee_movements', function (Blueprint $table) {
            $table->dropForeign(['fixed_asset_incident_id']);
            $table->dropUnique('employee_movement_fixed_asset_incident_unique');
            $table->dropColumn('fixed_asset_incident_id');
        });

        foreach (['fixed_asset_modification_requests', 'fixed_asset_major_discrepancy_requests', 'fixed_asset_handover_items'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('incident_id');
            });
        }

        Schema::dropIfExists('fixed_asset_incidents');
    }
};
