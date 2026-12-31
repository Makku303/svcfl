<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Persist order submission idempotency so retries return the
     * original order and its catalog snapshots.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('idempotency_key')->nullable()->after('order_number');
            $table->char('idempotency_payload_hash', 64)->nullable()->after('idempotency_key');
            $table->unique('idempotency_key', 'orders_idempotency_key_unique');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique('orders_idempotency_key_unique');
            $table->dropColumn(['idempotency_key', 'idempotency_payload_hash']);
        });
    }
};
