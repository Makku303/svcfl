<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Idempotency key for visit check-in (C1-T2).
     *
     * Owned by Visits per A2-T1 section 3. The client supplies a key
     * per check-in attempt so a retry (double submit, network retry)
     * replays the original visit instead of creating a duplicate
     * encounter. Unique so the database itself rejects a second row
     * for the same key. Nullable because factory-created and
     * legacy-imported visits carry no key; MySQL and SQLite both
     * permit multiple NULLs under a unique index.
     */
    public function up(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->string('idempotency_key')->nullable()->after('visit_number');
            $table->unique('idempotency_key');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->dropUnique(['idempotency_key']);
            $table->dropColumn('idempotency_key');
        });
    }
};
