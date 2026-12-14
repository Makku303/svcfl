<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Workflow states (B2-T2): explicit transition timestamps and reasons.
     *
     * Owned by the modules that own each table (A2-T1 section 3). A1-D03
     * requires every transition to record actor, timestamp, and reason
     * where exceptional; the actor is already recorded on the owning
     * record (registered_by, ordered_by, collected_by/received_by,
     * entered_by/authorized_by, received_by), so this migration adds the
     * missing timestamp and reason columns. Status columns stay plain
     * strings; the allowed values and transitions are enforced by the
     * per-module status enums and application services (B2-T2), not by
     * database enums, so state lists can evolve without migrations.
     */
    public function up(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->timestamp('completed_at')->nullable()->after('checked_in_at');
            $table->timestamp('cancelled_at')->nullable()->after('completed_at');
            $table->string('cancellation_reason')->nullable()->after('cancelled_at');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable()->after('status');
            $table->string('cancellation_reason')->nullable()->after('cancelled_at');
        });

        Schema::table('ordered_examinations', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable()->after('status');
            $table->string('cancellation_reason')->nullable()->after('cancelled_at');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->timestamp('reversed_at')->nullable()->after('status');
            $table->string('reversal_reason')->nullable()->after('reversed_at');
        });

        Schema::table('specimens', function (Blueprint $table) {
            $table->timestamp('rejected_at')->nullable()->after('received_at');
            $table->timestamp('recollection_required_at')->nullable()->after('rejected_at');
        });

        Schema::table('results', function (Blueprint $table) {
            $table->timestamp('reviewed_at')->nullable()->after('authorized_at');
            $table->timestamp('amended_at')->nullable()->after('released_at');
        });
    }

    public function down(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->dropColumn(['completed_at', 'cancelled_at', 'cancellation_reason']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['cancelled_at', 'cancellation_reason']);
        });

        Schema::table('ordered_examinations', function (Blueprint $table) {
            $table->dropColumn(['cancelled_at', 'cancellation_reason']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['reversed_at', 'reversal_reason']);
        });

        Schema::table('specimens', function (Blueprint $table) {
            $table->dropColumn(['rejected_at', 'recollection_required_at']);
        });

        Schema::table('results', function (Blueprint $table) {
            $table->dropColumn(['reviewed_at', 'amended_at']);
        });
    }
};
