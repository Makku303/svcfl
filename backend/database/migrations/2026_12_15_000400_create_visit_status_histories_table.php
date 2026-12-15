<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Visit status history (C1-T2): append-only encounter timeline.
     *
     * Owned by Visits per A2-T1 section 3. One row per status change:
     * the initial checked_in entry written at check-in, plus one row
     * for each later transition enforced by
     * ManageVisitWorkflowService. Mirrors the specimen_events
     * precedent: no updated_at column, and the VisitStatusHistory
     * model throws on update/delete, so the timeline cannot be
     * silently altered. Both keys restrict deletion. details carries
     * only operational identifiers (visit_number, patient_id,
     * previous/new status, cancellation reason) — never demographics.
     */
    public function up(): void
    {
        Schema::create('visit_status_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('visit_id')->constrained('visits')->restrictOnDelete();
            $table->string('status');
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('occurred_at');
            $table->json('details')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['visit_id', 'occurred_at']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visit_status_histories');
    }
};
