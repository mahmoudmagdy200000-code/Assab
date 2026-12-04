<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('asab_operations', function (Blueprint $table) {
            $table->bigInteger('amount')->default(0)->change();
        });

        Schema::table('asab_erp_batches', function (Blueprint $table) {
            $table->bigInteger('total_amount')->default(0)->change();
        });
    }

    public function down(): void
    {
        if (DB::table('asab_operations')->where('amount', '<', 0)->exists()
            || DB::table('asab_erp_batches')->where('total_amount', '<', 0)->exists()) {
            throw new RuntimeException('Cannot revert signed ERP amounts while purchase credits exist.');
        }

        Schema::table('asab_erp_batches', function (Blueprint $table) {
            $table->unsignedBigInteger('total_amount')->default(0)->change();
        });

        Schema::table('asab_operations', function (Blueprint $table) {
            $table->unsignedBigInteger('amount')->default(0)->change();
        });
    }
};
