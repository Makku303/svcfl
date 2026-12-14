<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Orders (B2-T1): selected billable lines (standalone examination
     * or package) with order-time snapshots.
     *
     * Owned by Orders per A2-T1 section 3. Exactly one of
     * examination_id / package_id must be set, matching line_type
     * ('examination'|'package'): enforced by a database CHECK
     * constraint (Laravel 11's Blueprint has no check() builder, so
     * raw SQL is issued per driver; SQLite and MySQL both support
     * CHECK). Snapshot columns freeze description/price at order time
     * so later catalog edits never rewrite historical orders
     * (ARCHITECTURE section 6). All foreign keys restrict deletion.
     */
    public function up(): void
    {
        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->string('line_type');
            $table->foreignId('examination_id')->nullable()->constrained('examinations')->restrictOnDelete();
            $table->foreignId('package_id')->nullable()->constrained('packages')->restrictOnDelete();
            $table->string('description_snapshot');
            $table->decimal('unit_price_snapshot', 12, 2);
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('line_total_snapshot', 12, 2)->nullable();
            $table->timestamps();

            $table->index('order_id');
            $table->index('line_type');
        });

        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            DB::statement(<<<'SQL'
                CREATE TRIGGER order_items_line_type_check_insert
                BEFORE INSERT ON order_items
                WHEN NOT (
                    (NEW.line_type = 'examination' AND NEW.examination_id IS NOT NULL AND NEW.package_id IS NULL)
                    OR (NEW.line_type = 'package' AND NEW.package_id IS NOT NULL AND NEW.examination_id IS NULL)
                )
                BEGIN
                    SELECT RAISE(ABORT, 'order_items requires exactly one of examination_id/package_id matching line_type');
                END
                SQL);
            DB::statement(<<<'SQL'
                CREATE TRIGGER order_items_line_type_check_update
                BEFORE UPDATE ON order_items
                WHEN NOT (
                    (NEW.line_type = 'examination' AND NEW.examination_id IS NOT NULL AND NEW.package_id IS NULL)
                    OR (NEW.line_type = 'package' AND NEW.package_id IS NOT NULL AND NEW.examination_id IS NULL)
                )
                BEGIN
                    SELECT RAISE(ABORT, 'order_items requires exactly one of examination_id/package_id matching line_type');
                END
                SQL);
        } elseif ($driver === 'mysql') {
            DB::statement(<<<'SQL'
                ALTER TABLE order_items ADD CONSTRAINT order_items_line_type_check CHECK (
                    (line_type = 'examination' AND examination_id IS NOT NULL AND package_id IS NULL)
                    OR (line_type = 'package' AND package_id IS NOT NULL AND examination_id IS NULL)
                )
                SQL);
        }
        // Other drivers: the invariant is documented here and enforced
        // by the C3 order-placement service; no silent allowance.
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS order_items_line_type_check_insert');
            DB::statement('DROP TRIGGER IF EXISTS order_items_line_type_check_update');
        } elseif ($driver === 'mysql') {
            DB::statement('ALTER TABLE order_items DROP CHECK order_items_line_type_check');
        }

        Schema::dropIfExists('order_items');
    }
};
