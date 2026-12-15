<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Patient merge history (C1-T1, A1-D01).
     *
     * Owned by PatientRegistry per A2-T1 section 3. A merge never
     * deletes or overwrites either source record: the duplicate
     * (source) patient keeps its row and history, gains a
     * merged_into_patient_id pointer to the surviving (target)
     * patient, and one patient_merges row records who merged what,
     * when, and why. Visits stay attached to the patient they were
     * created under; the pointer is how staff resolve the surviving
     * record without rewriting history.
     *
     * merged_into_patient_id is nullable (null = active record) and
     * self-referencing with restrictOnDelete so a merged-into patient
     * can never be silently cascaded away. patient_merges rows are
     * append-only history: both FKs restrict deletion.
     */
    public function up(): void
    {
        Schema::table('patients', function (Blueprint $table) {
            $table->foreignId('merged_into_patient_id')
                ->nullable()
                ->after('address')
                ->constrained('patients')
                ->restrictOnDelete();
            $table->timestamp('merged_at')->nullable()->after('merged_into_patient_id');
            $table->index('merged_into_patient_id');
        });

        Schema::create('patient_merges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('source_patient_id')->constrained('patients')->restrictOnDelete();
            $table->foreignId('target_patient_id')->constrained('patients')->restrictOnDelete();
            $table->foreignId('merged_by')->constrained('users')->restrictOnDelete();
            $table->string('reason');
            $table->timestamps();

            $table->index(['source_patient_id', 'created_at']);
            $table->index(['target_patient_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('patient_merges');

        Schema::table('patients', function (Blueprint $table) {
            $table->dropForeign(['merged_into_patient_id']);
            $table->dropIndex(['merged_into_patient_id']);
            $table->dropColumn(['merged_into_patient_id', 'merged_at']);
        });
    }
};
