<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * PatientRegistry (B2-T1): normalized patient demographics.
     *
     * Owned by PatientRegistry per A2-T1 section 3 (migrations stay in
     * database/migrations; ownership is recorded here). This file was an
     * unreleased scaffold (id + timestamps only) and is extended in place
     * per the B2-T1 brief; no released data depends on the old shape.
     *
     * The bigint id is the stable internal identifier (A1-D01: system
     * patient ID). Name, date of birth, and contact details are searchable
     * candidate-check fields only — deliberately NOT unique: possible
     * duplicates are reviewed by staff and never auto-merged (A1-D01).
     * date_of_birth and sex are nullable because no approved policy
     * requires them at registration (A1-D01 gated identifier list).
     * first_name/last_name are separate columns (not a single full_name)
     * so the exact name + DOB candidate search (A1-D01) can match on
     * structured parts; either part may be blank when unknown.
     */
    public function up(): void
    {
        Schema::create('patients', function (Blueprint $table) {
            $table->id();
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->date('date_of_birth')->nullable();
            $table->string('sex')->nullable();
            $table->string('contact_phone')->nullable();
            $table->string('email')->nullable();
            $table->string('address')->nullable();
            $table->timestamps();

            // Supports the A1-D01 exact name + DOB candidate search.
            $table->index(['last_name', 'first_name', 'date_of_birth']);
            $table->index('contact_phone');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('patients');
    }
};
