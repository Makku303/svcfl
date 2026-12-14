<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Catalog (B2-T1): package composition (component examinations).
     *
     * Owned by Catalog per A2-T1 section 3. Both foreign keys restrict
     * deletion: a package or examination in use by a composition cannot
     * be removed underneath it, preserving traceability of what a
     * package contained. unique(package_id, examination_id) prevents
     * the same component being listed twice in one package.
     */
    public function up(): void
    {
        Schema::create('package_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('package_id')->constrained('packages')->restrictOnDelete();
            $table->foreignId('examination_id')->constrained('examinations')->restrictOnDelete();
            $table->unsignedInteger('quantity')->default(1);
            $table->timestamps();

            $table->unique(['package_id', 'examination_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('package_items');
    }
};
