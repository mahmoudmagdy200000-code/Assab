<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('goods_receipts') || Schema::hasColumn('goods_receipts', 'internal_transfer_idempotency_key')) {
            return;
        }

        Schema::table('goods_receipts', function (Blueprint $table): void {
            $table->char('internal_transfer_idempotency_key', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('goods_receipts') || ! Schema::hasColumn('goods_receipts', 'internal_transfer_idempotency_key')) {
            return;
        }

        Schema::table('goods_receipts', function (Blueprint $table): void {
            $table->dropUnique(['internal_transfer_idempotency_key']);
            $table->dropColumn('internal_transfer_idempotency_key');
        });
    }
};
