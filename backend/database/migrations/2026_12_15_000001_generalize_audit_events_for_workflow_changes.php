<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Generalize audit_events for workflow changes (B3-T1).
     *
     * Owned by IdentityAccess (the module that owns the audit store
     * since B1-T3; A2-T1 section 3). The B1-T3 table already carries
     * the polymorphic entity reference, action vocabulary, and JSON
     * details payload B3-T1 needs, so no columns change. This
     * migration only retunes indexes for the auditor lookups B3-T1
     * adds:
     *
     * - (entity_type, entity_id, created_at) replaces
     *   (entity_type, entity_id): per-entity audit history is read
     *   chronologically, so the timestamp joins the index.
     * - (action, created_at): action-filtered audit review (the
     *   auditor endpoint's action filter) ordered by time.
     *
     * The (actor_id, created_at), (subject_id, created_at), and
     * (created_at) indexes from B1-T3 are unchanged.
     */
    public function up(): void
    {
        Schema::table('audit_events', function (Blueprint $table) {
            $table->dropIndex(['entity_type', 'entity_id']);
            $table->index(['entity_type', 'entity_id', 'created_at']);
            $table->index(['action', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('audit_events', function (Blueprint $table) {
            $table->dropIndex(['action', 'created_at']);
            $table->dropIndex(['entity_type', 'entity_id', 'created_at']);
            $table->index(['entity_type', 'entity_id']);
        });
    }
};
