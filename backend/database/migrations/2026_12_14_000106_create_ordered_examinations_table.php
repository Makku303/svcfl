<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Orders (B2-T1): resolved examination work items.
     *
     * Owned by Orders per A2-T1 section 3. A standalone order line
     * creates one work item; a package line creates one per component.
     * package_id/package_item_id record provenance when generated from
     * a package. unique(order_item_id, examination_id) prevents
     * accidental duplicate work items for the same line; legitimate
     * overlap (same examination standalone + via package) is a C3
     * policy decision on different order items, so it is unaffected.
     * Snapshots freeze catalog text at order time. status is
     * provisional; the final state machine is B2-T2 (A1-D03).
     */
    public function up(): void
    {
        Schema::create('ordered_examinations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->foreignId('order_item_id')->constrained('order_items')->restrictOnDelete();
            $table->foreignId('examination_id')->constrained('examinations')->restrictOnDelete();
            $table->foreignId('package_id')->nullable()->constrained('packages')->restrictOnDelete();
            $table->foreignId('package_item_id')->nullable()->constrained('package_items')->restrictOnDelete();
            $table->string('description_snapshot');
            $table->string('specimen_type_snapshot')->nullable();
            $table->string('status')->default('pending');
            $table->timestamps();

            $table->unique(['order_item_id', 'examination_id']);
            $table->index(['order_id', 'status']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ordered_examinations');
    }
};
