<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * C3-T1: every billable line must retain its charged total.
     *
     * Existing null totals cannot be safely reconstructed: a stored
     * total may include pricing decisions not represented by unit price
     * and quantity. Stop for explicit reconciliation instead of
     * rewriting historical order meaning.
     */
    public function up(): void
    {
        if (DB::table('order_items')->whereNull('line_total_snapshot')->exists()) {
            throw new RuntimeException(
                'Cannot require order line totals while order_items contains null line_total_snapshot values. '
                .'Reconcile those historical lines before rerunning this migration.'
            );
        }

        Schema::table('order_items', function (Blueprint $table) {
            $table->decimal('line_total_snapshot', 12, 2)->nullable(false)->change();
        });

        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->createSqliteLineTypeTriggers();
            $this->createSqliteLineTotalTriggers();
            $this->createSqliteQuantityTriggers();
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->dropSqliteLineTypeTriggers();
            $this->dropSqliteLineTotalTriggers();
            $this->dropSqliteQuantityTriggers();
        }

        Schema::table('order_items', function (Blueprint $table) {
            $table->decimal('line_total_snapshot', 12, 2)->nullable()->change();
        });

        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->createSqliteLineTypeTriggers();
            $this->createSqliteQuantityTriggers();
        }
    }

    private function createSqliteLineTypeTriggers(): void
    {
        $this->dropSqliteLineTypeTriggers();

        foreach (['insert', 'update'] as $event) {
            $eventKeyword = strtoupper($event);
            DB::statement(<<<SQL
                CREATE TRIGGER order_items_line_type_check_{$event}
                BEFORE {$eventKeyword} ON order_items
                WHEN NOT (
                    (NEW.line_type = 'examination' AND NEW.examination_id IS NOT NULL AND NEW.package_id IS NULL)
                    OR (NEW.line_type = 'package' AND NEW.package_id IS NOT NULL AND NEW.examination_id IS NULL)
                )
                BEGIN
                    SELECT RAISE(ABORT, 'order_items requires exactly one of examination_id/package_id matching line_type');
                END
                SQL);
        }
    }

    private function dropSqliteLineTypeTriggers(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS order_items_line_type_check_insert');
        DB::statement('DROP TRIGGER IF EXISTS order_items_line_type_check_update');
    }

    private function createSqliteLineTotalTriggers(): void
    {
        $this->dropSqliteLineTotalTriggers();

        foreach (['insert', 'update'] as $event) {
            $eventKeyword = strtoupper($event);
            DB::statement(<<<SQL
                CREATE TRIGGER order_items_line_total_check_{$event}
                BEFORE {$eventKeyword} ON order_items
                WHEN NEW.line_total_snapshot IS NULL
                BEGIN
                    SELECT RAISE(ABORT, 'order_items requires a line_total_snapshot');
                END
                SQL);
        }
    }

    private function dropSqliteLineTotalTriggers(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS order_items_line_total_check_insert');
        DB::statement('DROP TRIGGER IF EXISTS order_items_line_total_check_update');
    }

    private function createSqliteQuantityTriggers(): void
    {
        $this->dropSqliteQuantityTriggers();

        foreach (['insert', 'update'] as $event) {
            $eventKeyword = strtoupper($event);
            DB::statement(<<<SQL
                CREATE TRIGGER order_items_quantity_check_{$event}
                BEFORE {$eventKeyword} ON order_items
                WHEN NEW.quantity <= 0
                BEGIN
                    SELECT RAISE(ABORT, 'order_items quantity must be greater than zero');
                END
                SQL);
        }
    }

    private function dropSqliteQuantityTriggers(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS order_items_quantity_check_insert');
        DB::statement('DROP TRIGGER IF EXISTS order_items_quantity_check_update');
    }
};
