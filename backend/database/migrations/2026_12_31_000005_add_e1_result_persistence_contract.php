<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('results', function (Blueprint $table) {
            $table->text('critical_threshold_snapshot')->nullable()->after('reference_range_snapshot');
            $table->string('specimen_type_snapshot')->nullable()->after('critical_threshold_snapshot');
            $table->text('preparation_instructions_snapshot')->nullable()->after('specimen_type_snapshot');
            $table->json('clinical_metadata_snapshot')->nullable()->after('preparation_instructions_snapshot');
            $table->timestamp('metadata_snapshot_at')->nullable()->after('clinical_metadata_snapshot');
            $table->boolean('metadata_missing')->default(true)->after('metadata_snapshot_at');
            $table->string('validation_status')->default('incomplete')->after('metadata_missing');
            $table->json('validation_flags')->nullable()->after('validation_status');
            $table->boolean('pre_contract_release')->default(false)->after('validation_flags');
        });

        DB::table('results')
            ->where('status', 'released')
            ->update(['pre_contract_release' => true]);

        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            foreach (['insert', 'update'] as $event) {
                $eventKeyword = strtoupper($event);
                DB::statement(<<<SQL
                    CREATE TRIGGER results_persistence_contract_{$event}
                    BEFORE {$eventKeyword} ON results
                    WHEN NOT (
                        NEW.validation_status IN ('valid', 'invalid', 'incomplete', 'missing_metadata')
                        AND (
                            NEW.status <> 'released'
                            OR NEW.pre_contract_release = 1
                            OR (
                                NEW.value IS NOT NULL
                                AND trim(NEW.value) <> ''
                                AND NEW.validation_status = 'valid'
                                AND NEW.metadata_missing = 0
                            )
                        )
                    )
                    BEGIN
                        SELECT RAISE(ABORT, 'results persistence contract violated');
                    END
                    SQL);
            }
        } elseif ($driver === 'mysql') {
            DB::statement("ALTER TABLE results ADD CONSTRAINT results_persistence_contract_check CHECK (validation_status IN ('valid', 'invalid', 'incomplete', 'missing_metadata') AND (status <> 'released' OR pre_contract_release = 1 OR (value IS NOT NULL AND CHAR_LENGTH(TRIM(value)) > 0 AND validation_status = 'valid' AND metadata_missing = 0)))");
        }
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS results_persistence_contract_insert');
            DB::statement('DROP TRIGGER IF EXISTS results_persistence_contract_update');
        } elseif ($driver === 'mysql') {
            DB::statement('ALTER TABLE results DROP CHECK results_persistence_contract_check');
        }

        Schema::table('results', function (Blueprint $table) {
            $table->dropColumn([
                'critical_threshold_snapshot',
                'specimen_type_snapshot',
                'preparation_instructions_snapshot',
                'clinical_metadata_snapshot',
                'metadata_snapshot_at',
                'metadata_missing',
                'validation_status',
                'validation_flags',
                'pre_contract_release',
            ]);
        });
    }
};
