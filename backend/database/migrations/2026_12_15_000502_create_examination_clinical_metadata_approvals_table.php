<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Clinical metadata approvals (C2-T3, A1-D07).
     *
     * Append-only approval records for the four examination fields
     * that affect clinical interpretation/reporting: specimen_type,
     * preparation_instructions, reference_range, critical_threshold.
     * A value may be entered/enabled only when a covering approval
     * exists for that exact value (bound by value_hash), with an
     * identified source, a named approver (the staff user recording
     * the approval under enable_clinical_metadata), an approver role
     * label capturing the delegation (Laboratory Lead / Clinical
     * Governance Lead / Medical Director / Designated Product
     * Owner), and effective dates. No clinical values are seeded or
     * defaulted here — this table records approvals only.
     *
     * Pre-existing values entered before this gate remain stored
     * ("grandfather but review"): they read as pending_review until
     * an approval record covers them; nothing is deleted or silently
     * treated as approved.
     *
     * Database backstops (SQLite triggers / MySQL CHECK constraints,
     * following the C2-T1 precedent): field_name must be one of the
     * four gated fields, value_hash must be a 64-char hex sha256,
     * source/approver_role_label must be non-empty, and the
     * effective window must be sane (effective_to after
     * effective_from when both are set). Other drivers: the
     * invariants are documented here and enforced by
     * ManageCatalogService.
     */
    public function up(): void
    {
        Schema::create('examination_clinical_metadata_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('examination_id')->constrained('examinations')->restrictOnDelete();
            $table->string('field_name');
            $table->string('value_hash', 64);
            $table->string('source');
            $table->foreignId('approver_id')->constrained('users')->restrictOnDelete();
            $table->string('approver_role_label');
            $table->timestamp('effective_from');
            $table->timestamp('effective_to')->nullable();
            $table->timestamps();

            $table->index(['examination_id', 'field_name', 'effective_from']);
        });

        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $this->createSqliteTriggers();
        } elseif ($driver === 'mysql') {
            $this->createMysqlChecks();
        }
        // Other drivers: the invariants above are documented here and
        // enforced by ManageCatalogService; no silent allowance.
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $this->dropSqliteTriggers();
        } elseif ($driver === 'mysql') {
            $this->dropMysqlChecks();
        }

        Schema::dropIfExists('examination_clinical_metadata_approvals');
    }

    /**
     * SQLite BEFORE INSERT/UPDATE triggers with RAISE(ABORT), following
     * the C2-T1 precedent so violations surface as QueryException with
     * a readable message.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function sqliteTriggerDefinitions(): array
    {
        return [
            'examination_clinical_metadata_approvals_check' => [
                'examination_clinical_metadata_approvals',
                "NEW.field_name IN ('specimen_type', 'preparation_instructions', 'reference_range', 'critical_threshold')"
                    ." AND length(NEW.value_hash) = 64 AND NEW.value_hash NOT GLOB '*[^0-9a-f]*'"
                    .' AND length(trim(NEW.source)) > 0 AND length(trim(NEW.approver_role_label)) > 0'
                    .' AND (NEW.effective_to IS NULL OR NEW.effective_from IS NULL OR NEW.effective_to > NEW.effective_from)',
            ],
        ];
    }

    private function createSqliteTriggers(): void
    {
        foreach ($this->sqliteTriggerDefinitions() as $name => [$table, $condition]) {
            foreach (['insert', 'update'] as $event) {
                $eventKeyword = strtoupper($event);
                DB::statement(<<<SQL
                    CREATE TRIGGER {$name}_{$event}
                    BEFORE {$eventKeyword} ON {$table}
                    WHEN NOT ({$condition})
                    BEGIN
                        SELECT RAISE(ABORT, '{$name} violated on {$table}');
                    END
                    SQL);
            }
        }
    }

    private function dropSqliteTriggers(): void
    {
        foreach (array_keys($this->sqliteTriggerDefinitions()) as $name) {
            DB::statement("DROP TRIGGER IF EXISTS {$name}_insert");
            DB::statement("DROP TRIGGER IF EXISTS {$name}_update");
        }
    }

    /**
     * MySQL equivalents of the SQLite trigger conditions, expressed as
     * CHECK constraints (MySQL 8.0.16+ enforces them; older versions
     * parse and ignore them, in which case ManageCatalogService
     * remains the enforcement layer). Constraint names match the
     * SQLite trigger prefixes.
     *
     * @return array<string, string>
     */
    private function mysqlCheckDefinitions(): array
    {
        return [
            'examination_clinical_metadata_approvals_check' => "ALTER TABLE examination_clinical_metadata_approvals ADD CONSTRAINT examination_clinical_metadata_approvals_check CHECK (field_name IN ('specimen_type', 'preparation_instructions', 'reference_range', 'critical_threshold') AND CHAR_LENGTH(value_hash) = 64 AND value_hash REGEXP '^[0-9a-f]{64}$' AND CHAR_LENGTH(TRIM(source)) > 0 AND CHAR_LENGTH(TRIM(approver_role_label)) > 0 AND (effective_to IS NULL OR effective_from IS NULL OR effective_to > effective_from))",
        ];
    }

    private function createMysqlChecks(): void
    {
        // Guarded like the C2-T1 migration: MySQL/MariaDB DDL
        // auto-commits, so a partial failure can leave some CHECK
        // constraints created without the migration being recorded
        // as run. Skip constraints that already exist so a re-run
        // after such a partial failure is safe.
        $existing = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('CONSTRAINT_TYPE', 'CHECK')
            ->pluck('CONSTRAINT_NAME')
            ->all();

        foreach ($this->mysqlCheckDefinitions() as $name => $sql) {
            if (! in_array($name, $existing, true)) {
                DB::statement($sql);
            }
        }
    }

    private function dropMysqlChecks(): void
    {
        foreach (array_keys($this->mysqlCheckDefinitions()) as $name) {
            DB::statement("ALTER TABLE examination_clinical_metadata_approvals DROP CHECK {$name}");
        }
    }
};
