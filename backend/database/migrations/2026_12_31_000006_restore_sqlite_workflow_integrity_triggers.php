<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Later SQLite foreign-key column additions rebuild these tables and
     * discard triggers installed by the integrity-safeguards migration.
     *
     * @return array<string, array{table: string, condition: string}>
     */
    private function triggerDefinitions(): array
    {
        return [
            'ordered_examinations_status_check' => [
                'table' => 'ordered_examinations',
                'condition' => "NEW.status IN ('pending', 'in_progress', 'completed', 'cancelled')"
                    ." AND (NEW.status <> 'cancelled' OR (NEW.cancelled_at IS NOT NULL AND NEW.cancellation_reason IS NOT NULL AND trim(NEW.cancellation_reason) <> ''))",
            ],
            'payments_integrity_check' => [
                'table' => 'payments',
                'condition' => "NEW.status IN ('posted', 'reversed')"
                    .' AND NEW.amount <> 0'
                    .' AND (NEW.reverses_payment_id IS NULL OR NEW.reverses_payment_id <> NEW.id)',
            ],
        ];
    }

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            return;
        }

        foreach ($this->triggerDefinitions() as $name => $definition) {
            foreach (['insert', 'update'] as $event) {
                $eventKeyword = strtoupper($event);
                DB::statement(<<<SQL
                    CREATE TRIGGER IF NOT EXISTS {$name}_{$event}
                    BEFORE {$eventKeyword} ON {$definition['table']}
                    WHEN NOT ({$definition['condition']})
                    BEGIN
                        SELECT RAISE(ABORT, '{$name} violated on {$definition['table']}');
                    END
                    SQL);
            }
        }
    }

    public function down(): void
    {
        // These guards belong to the original integrity migration and
        // must remain while that migration is still applied.
    }
};
