<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asab_fixed_asset_import_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->char('company_id', 36);
            $table->char('created_by_id', 36);
            $table->string('file_name', 255);
            $table->char('file_hash', 64);
            $table->string('status', 20)->default('previewed');
            $table->json('rows');
            $table->json('result')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'file_hash'], 'asab_fa_import_company_hash_uq');
            $table->index(['company_id', 'status', 'created_at'], 'asab_fa_import_company_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asab_fixed_asset_import_batches');
    }
};
