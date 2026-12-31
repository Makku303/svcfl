<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('transaction_type')->default('payment');
            $table->foreignId('related_payment_id')
                ->nullable()
                ->constrained('payments')
                ->restrictOnDelete();
            $table->index('related_payment_id');
            $table->string('idempotency_key')->nullable();
            $table->string('idempotency_payload_hash', 64)->nullable();
            $table->string('reference_fingerprint', 64)->nullable()->unique();

            $table->unique(['received_by', 'idempotency_key']);
        });

        DB::table('payments')
            ->whereNotNull('reverses_payment_id')
            ->update(['transaction_type' => 'reversal']);
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique('payments_received_by_idempotency_key_unique');
            $table->dropUnique('payments_reference_fingerprint_unique');
            $table->dropConstrainedForeignId('related_payment_id');
            $table->dropColumn([
                'transaction_type',
                'idempotency_key',
                'idempotency_payload_hash',
                'reference_fingerprint',
            ]);
        });
    }
};
