<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Dual sign-off for reconciliation exceptions (B3-T3, 2026-12-15
     * standard, A1-D13).
     *
     * Owned by Operations per A2-T1 section 3. Exception sign-off now
     * requires two distinct accountable staff members (technical lead
     * and laboratory lead roles): the first sign-off records
     * signed_off_by/signed_off_at as before; a second, different
     * actor records second_signed_off_by/second_signed_off_at.
     * Cutover gates pass only when both are present. Nullable so
     * existing single-signed runs remain readable; they simply do
     * not satisfy the dual-sign-off gate until completed.
     */
    public function up(): void
    {
        Schema::table('legacy_reconciliation_runs', function (Blueprint $table) {
            $table->foreignId('second_signed_off_by')->nullable()->after('signed_off_at')
                ->constrained('users')->restrictOnDelete();
            $table->timestamp('second_signed_off_at')->nullable()->after('second_signed_off_by');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('legacy_reconciliation_runs', function (Blueprint $table) {
            $table->dropForeign(['second_signed_off_by']);
            $table->dropColumn(['second_signed_off_by', 'second_signed_off_at']);
        });
    }
};
