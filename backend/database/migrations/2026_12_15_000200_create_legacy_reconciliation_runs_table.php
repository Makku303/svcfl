<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Legacy reconciliation runs (B3-T3).
     *
     * Owned by Operations per ARCHITECTURE module ownership (the
     * reconciliation is an operational migration tool, not a clinical
     * workflow). One row per legacy:reconcile execution, including
     * dry runs, so every reconciliation attempt is attributable.
     *
     * The report JSON carries per-source source/target counts,
     * differences, exception references, and duplicate-candidate
     * groups — counts and operational identifiers only, never patient
     * demographics or clinical values. The verdict vocabulary
     * (reconciled / exceptions_pending_sign_off / failed) and the
     * sign-off fields are owned by ReconcileLegacyImportService
     * (B3-T3), not by database enums.
     *
     * signed_off_by/signed_off_at record the clinic-approved
     * acceptance of listed exceptions (A1-D13: zero unexplained
     * differences or explicitly signed-off exceptions). Sign-off is
     * an explicit, attributable act; it is never inferred.
     */
    public function up(): void
    {
        Schema::create('legacy_reconciliation_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->boolean('dry_run')->default(false);
            $table->string('status')->default('running');
            $table->string('verdict')->nullable();
            $table->unsignedInteger('source_diagnostics_count')->default(0);
            $table->unsignedInteger('target_diagnostics_count')->default(0);
            $table->unsignedInteger('source_packages_count')->default(0);
            $table->unsignedInteger('target_packages_count')->default(0);
            $table->unsignedInteger('source_examinations_count')->default(0);
            $table->unsignedInteger('target_examinations_count')->default(0);
            $table->unsignedInteger('legacy_users_count')->default(0);
            $table->unsignedInteger('legacy_results_count')->default(0);
            $table->unsignedInteger('exception_count')->default(0);
            $table->unsignedInteger('duplicate_candidate_groups')->default(0);
            $table->json('report')->nullable();
            $table->foreignId('signed_off_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('signed_off_at')->nullable();
            $table->text('sign_off_notes')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('verdict');
            $table->index('started_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_reconciliation_runs');
    }
};
