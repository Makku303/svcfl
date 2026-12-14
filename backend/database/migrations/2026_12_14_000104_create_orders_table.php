<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Orders (B2-T1): an order placed during a visit.
     *
     * Owned by Orders per A2-T1 section 3. order_number is unique and
     * assigned only when an order is created (A1-D02; generation is C3,
     * tests supply values). visit_id and ordered_by restrict deletion.
     * source is a free string (e.g. walk_in) — no enum policy is
     * invented here. status is provisional; the final state machine is
     * B2-T2 (A1-D03).
     */
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('visit_id')->constrained('visits')->restrictOnDelete();
            $table->string('order_number')->unique();
            $table->foreignId('ordered_by')->constrained('users')->restrictOnDelete();
            $table->string('source')->default('walk_in');
            $table->string('status')->default('placed');
            $table->timestamps();

            $table->index(['visit_id', 'created_at']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
