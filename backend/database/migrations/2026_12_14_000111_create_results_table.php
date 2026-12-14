<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Results (B2-T1): one result per ordered examination.
     *
     * Owned by Results per A2-T1 section 3. unique(
     * ordered_examination_id) enforces "one test result per ordered
     * test" (ARCHITECTURE section 6); corrections to released results
     * are amendments recorded in result_revisions, never a second
     * result row. value is text (no one-column-per-analyte table).
     * flag carries no invented thresholds (A1-D07/D08 gated).
     * reference_range_snapshot freezes the approved range at entry
     * time. status is provisional pending B2-T2 (A1-D03); entry_source
     * is a free string (manual/instrument). Self-authorization
     * prohibition (A1-D06) is a B2-T2/E* service+policy rule, not a
     * schema constraint.
     */
    public function up(): void
    {
        Schema::create('results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ordered_examination_id')->constrained('ordered_examinations')->restrictOnDelete();
            $table->text('value')->nullable();
            $table->string('unit')->nullable();
            $table->text('reference_range_snapshot')->nullable();
            $table->string('flag')->nullable();
            $table->string('status')->default('draft');
            $table->string('entry_source')->default('manual');
            $table->foreignId('entered_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('entered_at');
            $table->foreignId('authorized_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('authorized_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamps();

            $table->unique('ordered_examination_id');
            $table->index('status');
            $table->index('entered_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('results');
    }
};
