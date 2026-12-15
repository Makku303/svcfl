<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Catalog pricing and package versioning (C2-T1).
     *
     * Owned by Catalog per A2-T1 section 2.4. Builds on the B2-T1
     * catalog tables (examinations, packages, package_items):
     *
     * - examination_price_records / package_price_records: append-only
     *   effective-dated price history. The price applicable at a given
     *   time is the latest record whose effective_from is at or before
     *   that time (and whose effective_to, when set, is after it).
     *   examinations.unit_price / packages.unit_price remain the
     *   current-price cache kept in sync by ManageCatalogService;
     *   legacy-imported rows (0.00, no price records) resolve to the
     *   cache value, so existing data keeps working unchanged.
     * - package_versions: a package's composition is versioned with
     *   an effective window. package_items.package_version_id points
     *   at the version the component belongs to; legacy rows keep a
     *   NULL version and belong to the package's unversioned
     *   composition. Orders snapshot the version id and component
     *   list at order time (C3), so later composition edits never
     *   rewrite historical orders.
     * - packages.effective_from/effective_to (B2-T1) remain the
     *   package-level saleable window; a version window must sit
     *   inside it (enforced by ManageCatalogService).
     *
     * Database backstops (SQLite triggers / MySQL CHECK constraints,
     * following the B2-T3 precedent): price records require a
     * non-negative unit_price and a sane effective window
     * (effective_to after effective_from when both are set); package
     * versions require a sane window; examinations/packages require
     * a non-negative current price. Other drivers: the invariants
     * are documented here and enforced by ManageCatalogService.
     */
    public function up(): void
    {
        Schema::create('examination_price_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('examination_id')->constrained('examinations')->restrictOnDelete();
            $table->decimal('unit_price', 12, 2);
            $table->timestamp('effective_from');
            $table->timestamp('effective_to')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['examination_id', 'effective_from']);
        });

        Schema::create('package_price_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('package_id')->constrained('packages')->restrictOnDelete();
            $table->decimal('unit_price', 12, 2);
            $table->timestamp('effective_from');
            $table->timestamp('effective_to')->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['package_id', 'effective_from']);
        });

        Schema::create('package_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('package_id')->constrained('packages')->restrictOnDelete();
            $table->unsignedInteger('version_number');
            $table->timestamp('effective_from')->nullable();
            $table->timestamp('effective_to')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['package_id', 'version_number']);
            $table->index(['package_id', 'effective_from']);
        });

        Schema::table('package_items', function (Blueprint $table) {
            $table->foreignId('package_version_id')
                ->nullable()
                ->after('package_id')
                ->constrained('package_versions')
                ->restrictOnDelete();
        });

        Schema::table('packages', function (Blueprint $table) {
            $table->index(['is_active', 'effective_from', 'effective_to'], 'packages_orderable_index');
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

        Schema::table('packages', function (Blueprint $table) {
            $table->dropIndex('packages_orderable_index');
        });

        Schema::table('package_items', function (Blueprint $table) {
            $table->dropForeign(['package_version_id']);
            $table->dropColumn('package_version_id');
        });

        Schema::dropIfExists('package_versions');
        Schema::dropIfExists('package_price_records');
        Schema::dropIfExists('examination_price_records');
    }

    /**
     * SQLite BEFORE INSERT/UPDATE triggers with RAISE(ABORT), following
     * the order_items (B2-T1) and B2-T3 precedent so violations surface
     * as QueryException with a readable message.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function sqliteTriggerDefinitions(): array
    {
        return [
            'examination_price_records_check' => [
                'examination_price_records',
                'NEW.unit_price >= 0'
                    ." AND (NEW.effective_to IS NULL OR NEW.effective_from IS NULL OR NEW.effective_to > NEW.effective_from)",
            ],
            'package_price_records_check' => [
                'package_price_records',
                'NEW.unit_price >= 0'
                    ." AND (NEW.effective_to IS NULL OR NEW.effective_from IS NULL OR NEW.effective_to > NEW.effective_from)",
            ],
            'package_versions_check' => [
                'package_versions',
                "(NEW.effective_to IS NULL OR NEW.effective_from IS NULL OR NEW.effective_to > NEW.effective_from)",
            ],
            'examinations_price_check' => [
                'examinations',
                'NEW.unit_price >= 0',
            ],
            'packages_price_check' => [
                'packages',
                'NEW.unit_price >= 0'
                    ." AND (NEW.effective_to IS NULL OR NEW.effective_from IS NULL OR NEW.effective_to > NEW.effective_from)",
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
            'examination_price_records_check' => "ALTER TABLE examination_price_records ADD CONSTRAINT examination_price_records_check CHECK (unit_price >= 0 AND (effective_to IS NULL OR effective_from IS NULL OR effective_to > effective_from))",
            'package_price_records_check' => "ALTER TABLE package_price_records ADD CONSTRAINT package_price_records_check CHECK (unit_price >= 0 AND (effective_to IS NULL OR effective_from IS NULL OR effective_to > effective_from))",
            'package_versions_check' => "ALTER TABLE package_versions ADD CONSTRAINT package_versions_check CHECK (effective_to IS NULL OR effective_from IS NULL OR effective_to > effective_from)",
            'examinations_price_check' => "ALTER TABLE examinations ADD CONSTRAINT examinations_price_check CHECK (unit_price >= 0)",
            'packages_price_check' => "ALTER TABLE packages ADD CONSTRAINT packages_price_check CHECK (unit_price >= 0 AND (effective_to IS NULL OR effective_from IS NULL OR effective_to > effective_from))",
        ];
    }

    private function createMysqlChecks(): void
    {
        // Guarded like the B2-T3 migration: MySQL/MariaDB DDL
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
        foreach ($this->mysqlCheckDefinitions() as $name => $sql) {
            $table = match ($name) {
                'examination_price_records_check' => 'examination_price_records',
                'package_price_records_check' => 'package_price_records',
                'package_versions_check' => 'package_versions',
                'examinations_price_check' => 'examinations',
                'packages_price_check' => 'packages',
            };

            DB::statement("ALTER TABLE {$table} DROP CHECK {$name}");
        }
    }
};
