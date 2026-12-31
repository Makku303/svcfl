<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ordered_examinations', function (Blueprint $table) {
            $table->foreignId('package_version_id')
                ->nullable()
                ->after('package_id')
                ->constrained('package_versions')
                ->restrictOnDelete();
        });

        Schema::create('order_overlap_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->foreignId('standalone_order_item_id')->nullable()->constrained('order_items')->restrictOnDelete();
            $table->foreignId('package_order_item_id')->nullable()->constrained('order_items')->restrictOnDelete();
            $table->foreignId('examination_id')->constrained('examinations')->restrictOnDelete();
            $table->foreignId('package_id')->constrained('packages')->restrictOnDelete();
            $table->foreignId('package_version_id')->nullable()->constrained('package_versions')->restrictOnDelete();
            $table->string('decision');
            $table->string('reason');
            $table->foreignId('decided_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at');
            $table->timestamps();

            $table->unique(['order_id', 'examination_id', 'package_id'], 'order_overlap_unique');
            $table->index(['order_id', 'decided_at']);
        });

        if (DB::connection()->getDriverName() === 'sqlite') {
            foreach (['insert', 'update'] as $event) {
                $eventKeyword = strtoupper($event);
                DB::statement(<<<SQL
                    CREATE TRIGGER order_overlap_decisions_check_{$event}
                    BEFORE {$eventKeyword} ON order_overlap_decisions
                    WHEN NEW.decision NOT IN ('deduplicate', 'keep_separate')
                        OR TRIM(NEW.reason) = ''
                    BEGIN
                        SELECT RAISE(ABORT, 'order overlap decision and reason are required');
                    END
                    SQL);
            }
        } elseif (DB::connection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE order_overlap_decisions ADD CONSTRAINT order_overlap_decisions_check CHECK (decision IN ('deduplicate', 'keep_separate') AND CHAR_LENGTH(TRIM(reason)) > 0)");
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('DROP TRIGGER IF EXISTS order_overlap_decisions_check_insert');
            DB::statement('DROP TRIGGER IF EXISTS order_overlap_decisions_check_update');
        } elseif (DB::connection()->getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE order_overlap_decisions DROP CHECK order_overlap_decisions_check');
        }

        Schema::dropIfExists('order_overlap_decisions');

        Schema::table('ordered_examinations', function (Blueprint $table) {
            $table->dropForeign(['package_version_id']);
            $table->dropColumn('package_version_id');
        });
    }
};
