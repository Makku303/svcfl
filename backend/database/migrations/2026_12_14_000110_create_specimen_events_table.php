<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Specimens (B2-T1): append-only specimen history.
     *
     * Owned by Specimens per A2-T1 section 3. Mirrors the audit_events
     * precedent: no updated_at column, and the SpecimenEvent model
     * throws on update/delete. event_type is a provisional free string
     * (collected/received/rejected/recollection_required/routed);
     * final values are B2-T2/D1-D3. Both keys restrict deletion.
     */
    public function up(): void
    {
        Schema::create('specimen_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('specimen_id')->constrained('specimens')->restrictOnDelete();
            $table->string('event_type');
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('occurred_at');
            $table->json('details')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['specimen_id', 'occurred_at']);
            $table->index('event_type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('specimen_events');
    }
};
