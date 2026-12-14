<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Results (B2-T1): append-only review/authorization history.
     *
     * Owned by Results per A2-T1 section 3. Mirrors the audit_events
     * precedent: no updated_at column, and the ResultReview model
     * throws on update/delete, preserving review history (A1-D06).
     * decision is a provisional free string (approved/rejected);
     * final values and review criteria are B2-T2/E2 (A1-D06 gated).
     * Both keys restrict deletion.
     */
    public function up(): void
    {
        Schema::create('result_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('result_id')->constrained('results')->restrictOnDelete();
            $table->foreignId('reviewer_id')->constrained('users')->restrictOnDelete();
            $table->string('decision');
            $table->text('reason')->nullable();
            $table->timestamp('reviewed_at');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['result_id', 'reviewed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('result_reviews');
    }
};
