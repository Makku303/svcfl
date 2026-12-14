<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Specimens (B2-T1): accessioned specimens attached to work items.
     *
     * Owned by Specimens per A2-T1 section 3. ordered_examination_id is
     * the single traceability link (ARCHITECTURE section 6: specimens
     * attach to examination work items); no denormalized order copy is
     * kept, so the chain specimen -> work item -> order -> visit ->
     * patient is always derivable. accession_number and
     * barcode_identifier are unique operational identifiers; the
     * barcode is opaque and encodes no demographics (A1-D05).
     * replaces_specimen_id links a recollection to the rejected or
     * replaced specimen (A1-D05). rejection_reason is a free nullable
     * string: the approved reason list is gated (A1-D05) and must not
     * be invented here. status is provisional pending B2-T2 (A1-D03).
     */
    public function up(): void
    {
        Schema::create('specimens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ordered_examination_id')->constrained('ordered_examinations')->restrictOnDelete();
            $table->string('accession_number')->unique();
            $table->string('barcode_identifier')->unique();
            $table->string('specimen_type');
            $table->string('status')->default('awaiting_collection');
            $table->foreignId('collected_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('collected_at')->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('received_at')->nullable();
            $table->foreignId('replaces_specimen_id')->nullable()->constrained('specimens')->restrictOnDelete();
            $table->string('rejection_reason')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('ordered_examination_id');
            $table->index('collected_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('specimens');
    }
};
