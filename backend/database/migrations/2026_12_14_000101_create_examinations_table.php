<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Catalog (B2-T1): individually saleable examination definitions.
     *
     * Owned by Catalog per A2-T1 section 3. reference_range and
     * critical_threshold are nullable generic metadata columns only:
     * per A1-D07 no clinical values are seeded or defaulted here; C2/E1
     * store approved values (with source/approver/effective dates)
     * later. unit_price is the current catalog price; orders snapshot
     * it at order time so later edits never rewrite history.
     */
    public function up(): void
    {
        Schema::create('examinations', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('specimen_type')->nullable();
            $table->text('preparation_instructions')->nullable();
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->string('unit')->nullable();
            $table->text('reference_range')->nullable();
            $table->string('critical_threshold')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index('is_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('examinations');
    }
};
