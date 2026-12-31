<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Query performance and integrity safeguards (B2-T3).
     *
     * Owned by the modules that own each table (A2-T1 section 3).
     *
     * Indexes: ARCHITECTURE section 6 requires indexes for "status, and
     * timestamps used by worklists", and section 5 derives queue/worklist
     * displays from owning workflow state. B2-T1 added single-column
     * status indexes; this migration adds the composite
     * (status, timestamp) queue indexes those predicates need, without
     * duplicating any existing index:
     * - visits (status, checked_in_at): visit queue ordered by check-in.
     * - orders (status, created_at): order queue ordered by placement.
     * - ordered_examinations (status, created_at): laboratory worklist
     *   ordered by work-item creation.
     * - specimens (status, collected_at): collection worklist (collected
     *   specimens awaiting receipt, oldest first).
     * - specimens (status, received_at): receiving/bench worklist
     *   (received specimens awaiting processing, oldest first). Both
     *   specimen indexes are needed because collection and receipt are
     *   separate attributable events (A1-D05) with separate queues.
     * - results (status, entered_at): review/authorization queue ordered
     *   by entry time.
     * - payments (status, received_at): cashier/reversal queue ordered
     *   by receipt time.
     * No patient email index is added: email is not an approved search
     * identifier (A1-D01); contact_phone and the exact name+DOB index
     * already exist from B2-T1.
     *
     * Integrity safeguards: database-level backstops for invariants the
     * B2-T2 enums/services already enforce, following the order_items
     * precedent (SQLite BEFORE INSERT/UPDATE triggers; MySQL CHECK
     * constraints; other drivers documented, enforced by services).
     * Every rule below was verified against the B2-T2 services and the
     * existing test suite, which factory-creates rows directly in
     * intermediate states. Only rules that hold for every legitimate
     * row — including those factory-created states — are enforced:
     *
     * Status domains (from the B2-T2 status enums, the single source of
     * truth for allowed values):
     * - visits.status IN (checked_in, in_progress, completed, cancelled)
     * - orders.status IN (placed, in_progress, completed, cancelled)
     * - ordered_examinations.status IN (pending, in_progress, completed,
     *   cancelled)
     * - payments.status IN (posted, reversed)
     * - specimens.status IN (awaiting_collection, collected, received,
     *   in_process, completed, rejected, recollection_required)
     * - results.status IN (draft, entered, needs_review, authorized,
     *   released, amended)
     *
     * Status/timestamp/reason consistency — only where services always
     * set the stamps AND no existing test factory-creates the state
     * without them:
     * - cancelled visits/orders/work items require cancelled_at and a
     *   non-empty cancellation_reason. Services always set both
     *   (ManageVisitWorkflowService::cancel,
     *   ManageOrderWorkflowService::cancel/cancelWorkItem, including
     *   cascade updates), and no test factory-creates a cancelled row.
     * - recollection_required specimens require
     *   recollection_required_at and a non-empty rejection_reason.
     *   ManageSpecimenWorkflowService::requireRecollection always sets
     *   both, and no test factory-creates this state.
     * - needs_review results require reviewed_at.
     *   ManageResultWorkflowService::requestChanges always sets it, and
     *   no test factory-creates this state.
     * - authorized results require authorized_by and authorized_at.
     *   ManageResultWorkflowService::authorize always sets both, and no
     *   test factory-creates an authorized result.
     * - amended results require amended_at.
     *   ManageResultWorkflowService::amend always sets it (and clears
     *   the authorized/released stamps), and no test factory-creates an
     *   amended result.
     *
     * Deliberately NOT enforced (would break existing tests that
     * factory-create intermediate states without stamps; services still
     * enforce these at the application layer):
     * - visits.status = completed => completed_at: tests factory-create
     *   Completed visits without completed_at.
     * - specimens.status = rejected => rejected_at: tests factory-create
     *   Rejected specimens without rejected_at (SpecimenModelTest sets
     *   only rejection_reason; ManageSpecimenWorkflowServiceTest creates
     *   bare Rejected rows). The rejection_reason half of that rule
     *   would also fail the bare factory creates, so neither half is
     *   enforced here.
     * - payments.status = reversed => reversed_at + reversal_reason:
     *   ManagePaymentWorkflowServiceTest factory-creates a Reversed
     *   payment without stamps.
     * - results.status = released => released_at (and authorized_at):
     *   ManageResultWorkflowServiceTest factory-creates a Released
     *   result without released_at/authorized_at in the
     *   amendment-permission test.
     * - Reverse directions (e.g. cancelled_at set => status cancelled)
     *   are not enforced: stamps are historical facts that may
     *   legitimately survive later transitions (e.g. amended results
     *   keep reviewed_at; a re-authorized result keeps amended_at).
     *
     * Self-reference guards (universally true; a row can never
     * legitimately reference itself):
     * - specimens.replaces_specimen_id <> id
     * - payments.reverses_payment_id <> id
     * On INSERT the id is not yet known to the trigger (NEW.id is NULL
     * under AUTOINCREMENT), so the guard bites on UPDATE; the FK plus
     * service creation flow (recollect/reverse link to an existing row)
     * prevents self-reference at creation time. MySQL cannot express
     * this guard as a CHECK constraint at all: referencing an
     * AUTO_INCREMENT column in a CHECK clause is rejected (error
     * 1901), so the MySQL checks below omit the self-reference clause
     * and rely on the FK + service flow, as on INSERT under SQLite.
     *
     * Quantity/amount guards (universally true):
     * - order_items.quantity > 0 and package_items.quantity > 0:
     *   quantities are counts of billable lines/components; factories
     *   and services only ever use positive values. (Columns are
     *   unsignedInteger, so this also rejects the otherwise-legal 0.)
     * - payments.amount <> 0: a zero payment is meaningless; reversals
     *   are negated amounts, so negative amounts remain legal.
     * - payment_items.amount > 0 is NOT enforced: allocation sign
     *   semantics for reversal allocations are a C4 decision (posting/
     *   allocation rules are not yet implemented), so the sign of a
     *   payment_items row is ambiguous today. Skipped deliberately.
     */
    public function up(): void
    {
        // Guarded with hasIndex: MySQL DDL auto-commits, so a failure
        // part-way through this migration (e.g. a rejected CHECK
        // constraint) leaves earlier indexes created without the
        // migration being recorded as run. Skipping existing indexes
        // makes a re-run after such a partial failure safe.
        $indexes = [
            'visits' => [['status', 'checked_in_at'], 'visits_status_checked_in_at_index'],
            'orders' => [['status', 'created_at'], 'orders_status_created_at_index'],
            'ordered_examinations' => [['status', 'created_at'], 'ordered_examinations_status_created_at_index'],
            'specimens' => [
                [['status', 'collected_at'], 'specimens_status_collected_at_index'],
                [['status', 'received_at'], 'specimens_status_received_at_index'],
            ],
            'results' => [['status', 'entered_at'], 'results_status_entered_at_index'],
            'payments' => [['status', 'received_at'], 'payments_status_received_at_index'],
        ];

        foreach ($indexes as $tableName => $tableIndexes) {
            // Single-index tables are stored as one [columns, name]
            // pair: element 0 is the columns array, element 1 the name.
            if (isset($tableIndexes[1]) && is_string($tableIndexes[1])) {
                $tableIndexes = [$tableIndexes];
            }

            foreach ($tableIndexes as [$columns, $indexName]) {
                if (! Schema::hasIndex($tableName, $indexName)) {
                    Schema::table($tableName, function (Blueprint $table) use ($columns, $indexName) {
                        $table->index($columns, $indexName);
                    });
                }
            }
        }

        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $this->createSqliteTriggers();
        } elseif ($driver === 'mysql') {
            $this->createMysqlChecks();
        }
        // Other drivers: the invariants above are documented here and
        // enforced by the B2-T2 services; no silent allowance.
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $this->dropSqliteTriggers();
        } elseif ($driver === 'mysql') {
            $this->dropMysqlChecks();
        }

        Schema::table('visits', function (Blueprint $table) {
            $table->dropIndex('visits_status_checked_in_at_index');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_status_created_at_index');
        });

        Schema::table('ordered_examinations', function (Blueprint $table) {
            $table->dropIndex('ordered_examinations_status_created_at_index');
        });

        Schema::table('specimens', function (Blueprint $table) {
            $table->dropIndex('specimens_status_collected_at_index');
            $table->dropIndex('specimens_status_received_at_index');
        });

        Schema::table('results', function (Blueprint $table) {
            $table->dropIndex('results_status_entered_at_index');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex('payments_status_received_at_index');
        });
    }

    /**
     * SQLite has no CHECK enforcement gap to exploit here — it does
     * support CHECK, but the established project precedent
     * (order_items, B2-T1) uses BEFORE INSERT/UPDATE triggers with
     * RAISE(ABORT) so violations surface as QueryException with a
     * readable message. The same conditions are expressed as CHECK
     * constraints for MySQL below.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function sqliteTriggerDefinitions(): array
    {
        return [
            'visits_status_check' => [
                'visits',
                "NEW.status IN ('checked_in', 'in_progress', 'completed', 'cancelled')"
                    ." AND (NEW.status <> 'cancelled' OR (NEW.cancelled_at IS NOT NULL AND NEW.cancellation_reason IS NOT NULL AND trim(NEW.cancellation_reason) <> ''))",
            ],
            'orders_status_check' => [
                'orders',
                "NEW.status IN ('placed', 'in_progress', 'completed', 'cancelled')"
                    ." AND (NEW.status <> 'cancelled' OR (NEW.cancelled_at IS NOT NULL AND NEW.cancellation_reason IS NOT NULL AND trim(NEW.cancellation_reason) <> ''))",
            ],
            'ordered_examinations_status_check' => [
                'ordered_examinations',
                "NEW.status IN ('pending', 'in_progress', 'completed', 'cancelled')"
                    ." AND (NEW.status <> 'cancelled' OR (NEW.cancelled_at IS NOT NULL AND NEW.cancellation_reason IS NOT NULL AND trim(NEW.cancellation_reason) <> ''))",
            ],
            'payments_integrity_check' => [
                'payments',
                "NEW.status IN ('posted', 'reversed')"
                    .' AND NEW.amount <> 0'
                    .' AND (NEW.reverses_payment_id IS NULL OR NEW.reverses_payment_id <> NEW.id)',
            ],
            'specimens_integrity_check' => [
                'specimens',
                "NEW.status IN ('awaiting_collection', 'collected', 'received', 'in_process', 'completed', 'rejected', 'recollection_required')"
                    ." AND (NEW.status <> 'recollection_required' OR (NEW.recollection_required_at IS NOT NULL AND NEW.rejection_reason IS NOT NULL AND trim(NEW.rejection_reason) <> ''))"
                    .' AND (NEW.replaces_specimen_id IS NULL OR NEW.replaces_specimen_id <> NEW.id)',
            ],
            'results_status_check' => [
                'results',
                "NEW.status IN ('draft', 'entered', 'needs_review', 'authorized', 'released', 'amended')"
                    ." AND (NEW.status <> 'needs_review' OR NEW.reviewed_at IS NOT NULL)"
                    ." AND (NEW.status <> 'authorized' OR (NEW.authorized_by IS NOT NULL AND NEW.authorized_at IS NOT NULL))"
                    ." AND (NEW.status <> 'amended' OR NEW.amended_at IS NOT NULL)",
            ],
            'order_items_quantity_check' => [
                'order_items',
                'NEW.quantity > 0',
            ],
            'package_items_quantity_check' => [
                'package_items',
                'NEW.quantity > 0',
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
     * parse and ignore them, in which case the B2-T2 services remain
     * the enforcement layer). Constraint names match the SQLite
     * trigger prefixes.
     *
     * @return array<string, string>
     */
    private function mysqlCheckDefinitions(): array
    {
        return [
            'visits_status_check' => "ALTER TABLE visits ADD CONSTRAINT visits_status_check CHECK (status IN ('checked_in', 'in_progress', 'completed', 'cancelled') AND (status <> 'cancelled' OR (cancelled_at IS NOT NULL AND cancellation_reason IS NOT NULL AND TRIM(cancellation_reason) <> '')))",
            'orders_status_check' => "ALTER TABLE orders ADD CONSTRAINT orders_status_check CHECK (status IN ('placed', 'in_progress', 'completed', 'cancelled') AND (status <> 'cancelled' OR (cancelled_at IS NOT NULL AND cancellation_reason IS NOT NULL AND TRIM(cancellation_reason) <> '')))",
            'ordered_examinations_status_check' => "ALTER TABLE ordered_examinations ADD CONSTRAINT ordered_examinations_status_check CHECK (status IN ('pending', 'in_progress', 'completed', 'cancelled') AND (status <> 'cancelled' OR (cancelled_at IS NOT NULL AND cancellation_reason IS NOT NULL AND TRIM(cancellation_reason) <> '')))",
            'payments_integrity_check' => "ALTER TABLE payments ADD CONSTRAINT payments_integrity_check CHECK (status IN ('posted', 'reversed') AND amount <> 0)",
            'specimens_integrity_check' => "ALTER TABLE specimens ADD CONSTRAINT specimens_integrity_check CHECK (status IN ('awaiting_collection', 'collected', 'received', 'in_process', 'completed', 'rejected', 'recollection_required') AND (status <> 'recollection_required' OR (recollection_required_at IS NOT NULL AND rejection_reason IS NOT NULL AND TRIM(rejection_reason) <> '')))",
            'results_status_check' => "ALTER TABLE results ADD CONSTRAINT results_status_check CHECK (status IN ('draft', 'entered', 'needs_review', 'authorized', 'released', 'amended') AND (status <> 'needs_review' OR reviewed_at IS NOT NULL) AND (status <> 'authorized' OR (authorized_by IS NOT NULL AND authorized_at IS NOT NULL)) AND (status <> 'amended' OR amended_at IS NOT NULL))",
            'order_items_quantity_check' => 'ALTER TABLE order_items ADD CONSTRAINT order_items_quantity_check CHECK (quantity > 0)',
            'package_items_quantity_check' => 'ALTER TABLE package_items ADD CONSTRAINT package_items_quantity_check CHECK (quantity > 0)',
        ];
    }

    private function createMysqlChecks(): void
    {
        // Guarded like the indexes above: MySQL/MariaDB DDL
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
                'visits_status_check' => 'visits',
                'orders_status_check' => 'orders',
                'ordered_examinations_status_check' => 'ordered_examinations',
                'payments_integrity_check' => 'payments',
                'specimens_integrity_check' => 'specimens',
                'results_status_check' => 'results',
                'order_items_quantity_check' => 'order_items',
                'package_items_quantity_check' => 'package_items',
            };

            DB::statement("ALTER TABLE {$table} DROP CHECK {$name}");
        }
    }
};
