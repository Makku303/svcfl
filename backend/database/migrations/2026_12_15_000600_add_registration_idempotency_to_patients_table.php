<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Registration idempotency (C1 follow-up, 2026-12-15 standard).
     *
     * Owned by PatientRegistry per A2-T1 section 3. The client supplies
     * a key per registration attempt so a retry (double submit, network
     * retry) replays the original patient instead of creating a
     * duplicate record — the same pattern as visit check-in (C1-T2).
     * Unique so the database itself rejects a second row for the same
     * key. Nullable because factory-created and legacy-imported
     * patients carry no key; MySQL and SQLite both permit multiple
     * NULLs under a unique index.
     *
     * registered_by records the registering staff member so a key
     * replayed by a different actor conflicts (409) instead of
     * silently returning another staff member's registration.
     */
    public function up(): void
    {
        Schema::table('patients', function (Blueprint $table) {
            $table->string('registration_idempotency_key')->nullable()->after('address');
            $table->foreignId('registered_by')->nullable()->after('registration_idempotency_key')
                ->constrained('users')->restrictOnDelete();
            $table->unique('registration_idempotency_key');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('patients', function (Blueprint $table) {
            $table->dropForeign(['registered_by']);
            $table->dropUnique(['registration_idempotency_key']);
            $table->dropColumn(['registration_idempotency_key', 'registered_by']);
        });
    }
};
