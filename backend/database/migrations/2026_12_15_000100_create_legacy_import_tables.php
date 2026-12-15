<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Legacy import bookkeeping (B3-T2).
     *
     * Owned by Operations per ARCHITECTURE module ownership (audit /
     * operations infrastructure; the import is an operational migration
     * tool, not a clinical workflow). Two tables:
     *
     * - legacy_import_runs: one row per legacy:import execution,
     *   including dry runs, so every import attempt is attributable.
     * - legacy_import_records: one row per source record, keyed by
     *   (source_table, source_key). The unique constraint is the
     *   idempotency backbone: rerunning the import finds the existing
     *   row and skips the source record instead of duplicating target
     *   records (A1-D13). Nullable FKs point at the created target
     *   records; exceptions and the raw source row are kept as JSON so
     *   unsupported/ambiguous cases stay visible for B3-T3.
     *
     * Status values are plain strings; the allowed vocabulary is owned
     * by ImportLegacyRecordsService (B3-T2), not by database enums.
     */
    public function up(): void
    {
        Schema::create('legacy_import_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->boolean('dry_run')->default(false);
            $table->string('status')->default('running');
            $table->unsignedInteger('packages_read')->default(0);
            $table->unsignedInteger('packages_imported')->default(0);
            $table->unsignedInteger('packages_skipped')->default(0);
            $table->unsignedInteger('packages_exceptions')->default(0);
            $table->unsignedInteger('examinations_read')->default(0);
            $table->unsignedInteger('examinations_imported')->default(0);
            $table->unsignedInteger('examinations_skipped')->default(0);
            $table->unsignedInteger('examinations_exceptions')->default(0);
            $table->unsignedInteger('diagnostics_read')->default(0);
            $table->unsignedInteger('diagnostics_imported')->default(0);
            $table->unsignedInteger('diagnostics_skipped')->default(0);
            $table->unsignedInteger('diagnostics_exceptions')->default(0);
            $table->unsignedInteger('legacy_users_count')->default(0);
            $table->unsignedInteger('legacy_results_count')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('started_at');
        });

        Schema::create('legacy_import_records', function (Blueprint $table) {
            $table->id();
            $table->string('source_table');
            $table->string('source_key');
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('status')->default('pending');
            $table->foreignId('patient_id')->nullable()->constrained('patients')->restrictOnDelete();
            $table->foreignId('visit_id')->nullable()->constrained('visits')->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('orders')->restrictOnDelete();
            $table->foreignId('examination_id')->nullable()->constrained('examinations')->restrictOnDelete();
            $table->foreignId('package_id')->nullable()->constrained('packages')->restrictOnDelete();
            $table->foreignId('import_run_id')->nullable()->constrained('legacy_import_runs')->restrictOnDelete();
            $table->json('exceptions')->nullable();
            $table->json('source_snapshot')->nullable();
            $table->timestamps();

            $table->unique(['source_table', 'source_key']);
            $table->index('status');
            $table->index('source_table');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_import_records');
        Schema::dropIfExists('legacy_import_runs');
    }
};
