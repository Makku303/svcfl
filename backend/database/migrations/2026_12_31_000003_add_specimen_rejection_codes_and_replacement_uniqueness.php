<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SQLite table rebuilds for column renames can discard table triggers.
        $this->dropSpecimenIntegrityGuard();

        Schema::table('specimens', function (Blueprint $table) {
            $table->renameColumn('rejection_reason', 'rejection_reason_detail');
        });

        Schema::table('specimens', function (Blueprint $table) {
            $table->string('rejection_reason_code')->nullable()->after('rejection_reason_detail');
            $table->unique('replaces_specimen_id');
        });

        $this->createSpecimenIntegrityGuard(true);
    }

    public function down(): void
    {
        $this->dropSpecimenIntegrityGuard();

        Schema::table('specimens', function (Blueprint $table) {
            $table->dropUnique('specimens_replaces_specimen_id_unique');
            $table->dropColumn('rejection_reason_code');
            $table->renameColumn('rejection_reason_detail', 'rejection_reason');
        });

        $this->createSpecimenIntegrityGuard(false);
    }

    private function dropSpecimenIntegrityGuard(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS specimens_integrity_check_insert');
            DB::statement('DROP TRIGGER IF EXISTS specimens_integrity_check_update');
        } elseif ($driver === 'mysql' && $this->mysqlCheckExists()) {
            DB::statement('ALTER TABLE specimens DROP CHECK specimens_integrity_check');
        }
    }

    private function createSpecimenIntegrityGuard(bool $usesCodedReasons): void
    {
        $driver = DB::connection()->getDriverName();
        $prefix = $driver === 'sqlite' ? 'NEW.' : '';
        $reasonRequirement = $usesCodedReasons
            ? "({$prefix}rejection_reason_code IS NOT NULL OR {$prefix}rejection_reason_detail IS NOT NULL)"
                ." AND ({$prefix}rejection_reason_code IS NULL OR {$prefix}rejection_reason_code IN ('insufficient_quantity', 'hemolyzed', 'clotted', 'wrong_container', 'mislabeled_or_unlabeled', 'contaminated', 'expired_or_improper_transport', 'patient_mismatch', 'other'))"
                ." AND ({$prefix}rejection_reason_code <> 'other' OR {$prefix}rejection_reason_detail IS NOT NULL)"
            : "({$prefix}rejection_reason IS NOT NULL AND trim({$prefix}rejection_reason) <> '')";

        if ($driver === 'sqlite') {
            $condition = "NEW.status IN ('awaiting_collection', 'collected', 'received', 'in_process', 'completed', 'rejected', 'recollection_required')"
                ." AND (NEW.status <> 'recollection_required' OR (NEW.recollection_required_at IS NOT NULL AND {$reasonRequirement}))"
                .' AND (NEW.replaces_specimen_id IS NULL OR NEW.replaces_specimen_id <> NEW.id)';

            foreach (['insert', 'update'] as $event) {
                $eventKeyword = strtoupper($event);
                DB::statement(<<<SQL
                    CREATE TRIGGER specimens_integrity_check_{$event}
                    BEFORE {$eventKeyword} ON specimens
                    WHEN NOT ({$condition})
                    BEGIN
                        SELECT RAISE(ABORT, 'specimens_integrity_check violated on specimens');
                    END
                    SQL);
            }
        } elseif ($driver === 'mysql') {
            DB::statement(
                'ALTER TABLE specimens ADD CONSTRAINT specimens_integrity_check CHECK ('
                    ."status IN ('awaiting_collection', 'collected', 'received', 'in_process', 'completed', 'rejected', 'recollection_required')"
                    ." AND (status <> 'recollection_required' OR (recollection_required_at IS NOT NULL AND {$reasonRequirement}))"
                    .')',
            );
        }
    }

    private function mysqlCheckExists(): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'specimens')
            ->where('CONSTRAINT_NAME', 'specimens_integrity_check')
            ->where('CONSTRAINT_TYPE', 'CHECK')
            ->exists();
    }
};
