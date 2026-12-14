<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Orders (B2-T1): payment transactions against an order.
     *
     * Owned by Orders per A2-T1 section 3. Schema only here; full
     * payment posting rules are C4 (A1-D04). receipt_number is unique
     * when set (system-generated per transaction; generation is C4)
     * and nullable so a payment can exist before its receipt is
     * issued. method is a free string (cash/card at launch per
     * A1-D04) — no invented policy. Payment status is independent of
     * laboratory status (A1-D04) and provisional pending B2-T2.
     * Reversals/refunds are new transactions linked via
     * reverses_payment_id, never edits or deletions (A1-D04).
     */
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('method');
            $table->string('reference')->nullable();
            $table->string('receipt_number')->nullable()->unique();
            $table->foreignId('received_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('received_at');
            $table->string('status')->default('posted');
            $table->foreignId('reverses_payment_id')->nullable()->constrained('payments')->restrictOnDelete();
            $table->timestamps();

            $table->index(['order_id', 'received_at']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
