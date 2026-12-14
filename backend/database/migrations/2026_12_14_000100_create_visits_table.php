<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Visits (B2-T1): one walk-in encounter per visit.
     *
     * Owned by Visits per A2-T1 section 3. visit_number is unique
     * (A1-D02: allocated atomically at check-in in YYYYMMDD-#### format;
     * generation is a C1 concern, here it is just a unique string).
     * patient_id and registered_by restrict deletion so encounter
     * history can never be silently cascaded away. status is a plain
     * string with provisional baseline values; the final state machine
     * is B2-T2 (A1-D03).
     */
    public function up(): void
    {
        Schema::create('visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('patient_id')->constrained('patients')->restrictOnDelete();
            $table->string('visit_number')->unique();
            $table->timestamp('checked_in_at');
            $table->foreignId('registered_by')->constrained('users')->restrictOnDelete();
            $table->string('status')->default('checked_in');
            $table->timestamps();

            $table->index(['patient_id', 'checked_in_at']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visits');
    }
};
