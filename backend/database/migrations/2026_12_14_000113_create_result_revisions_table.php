<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Results (B2-T1): append-only amendment history.
     *
     * Owned by Results per A2-T1 section 3. Mirrors the audit_events
     * precedent: no updated_at column, and the ResultRevision model
     * throws on update/delete. Released results are immutable;
     * corrections create a revision row with prior/replacement values
     * and a required reason (A1-D03/D06). Both keys restrict deletion.
     */
    public function up(): void
    {
        Schema::create('result_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('result_id')->constrained('results')->restrictOnDelete();
            $table->text('prior_value')->nullable();
            $table->text('replacement_value')->nullable();
            $table->text('reason');
            $table->foreignId('revised_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('revised_at');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['result_id', 'revised_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('result_revisions');
    }
};
