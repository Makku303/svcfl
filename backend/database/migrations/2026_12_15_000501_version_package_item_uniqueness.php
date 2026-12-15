<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Catalog (C2-T1 follow-up): version-scoped package composition
     * uniqueness.
     *
     * B2-T1 enforced unique(package_id, examination_id) on
     * package_items, which prevents listing the same component twice
     * in one package. With versioned compositions (C2-T1), the same
     * examination legitimately appears in successive versions, so
     * uniqueness moves to (package_version_id, examination_id): one
     * row per examination per version. Legacy unversioned rows keep
     * package_version_id NULL; SQLite/MySQL treat NULLs as distinct
     * in unique indexes, so their per-package uniqueness is enforced
     * by ManageCatalogService::resolveComponents instead.
     */
    public function up(): void
    {
        Schema::table('package_items', function (Blueprint $table) {
            $table->dropUnique(['package_id', 'examination_id']);
        });

        Schema::table('package_items', function (Blueprint $table) {
            $table->unique(['package_version_id', 'examination_id']);
        });

        // SQLite rebuilds the table to drop the old unique constraint,
        // which drops the B2-T3 package_items_quantity_check triggers.
        // Recreate them (IF NOT EXISTS keeps this safe on drivers or
        // paths where the rebuild did not happen). MySQL CHECK
        // constraints survive index changes, so nothing is needed there.
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement(<<<'SQL'
                CREATE TRIGGER IF NOT EXISTS package_items_quantity_check_insert
                BEFORE INSERT ON package_items
                WHEN NOT (NEW.quantity > 0)
                BEGIN
                    SELECT RAISE(ABORT, 'package_items_quantity_check violated on package_items');
                END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER IF NOT EXISTS package_items_quantity_check_update
                BEFORE UPDATE ON package_items
                WHEN NOT (NEW.quantity > 0)
                BEGIN
                    SELECT RAISE(ABORT, 'package_items_quantity_check violated on package_items');
                END
                SQL);
        }
    }

    public function down(): void
    {
        Schema::table('package_items', function (Blueprint $table) {
            $table->dropUnique(['package_version_id', 'examination_id']);
        });

        Schema::table('package_items', function (Blueprint $table) {
            $table->unique(['package_id', 'examination_id']);
        });
    }
};
