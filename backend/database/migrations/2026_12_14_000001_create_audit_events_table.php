<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * IdentityAccess (B1-T3): append-only audit events for staff-account
     * and access changes.
     *
     * Owned by IdentityAccess per A2-T1 section 3 (migrations stay in
     * database/migrations; ownership is recorded here). The general
     * audit-event infrastructure is B3-T1; this table is the identity/
     * access slice B1-T3 requires, designed so B3-T1 can generalize it.
     *
     * actor_id and subject_id use restrictOnDelete: audit history must
     * survive account deactivation and must never be silently cascaded
     * away when a staff record is removed. There is deliberately no
     * updated_at column: rows are immutable once written.
     */
    public function up(): void
    {
        Schema::create('audit_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('action');
            $table->string('entity_type');
            $table->unsignedBigInteger('entity_id');
            $table->foreignId('subject_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->json('details')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['entity_type', 'entity_id']);
            $table->index(['actor_id', 'created_at']);
            $table->index(['subject_id', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_events');
    }
};
