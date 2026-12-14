<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Orders (B2-T1): allocation of a payment to billable order items.
     *
     * Owned by Orders per A2-T1 section 3. Supports partial payment
     * (A1-D04): one payment may allocate to several order items, and
     * an order item may receive several payments over time.
     * unique(payment_id, order_item_id) prevents double-allocation of
     * the same line within one transaction. Both keys restrict
     * deletion.
     */
    public function up(): void
    {
        Schema::create('payment_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained('payments')->restrictOnDelete();
            $table->foreignId('order_item_id')->constrained('order_items')->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->timestamps();

            $table->unique(['payment_id', 'order_item_id']);
            $table->index('order_item_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_items');
    }
};
