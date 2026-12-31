<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('result_releases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('result_id')->constrained('results')->restrictOnDelete();
            $table->unsignedInteger('release_number');
            $table->uuid('release_reference')->unique();
            $table->foreignId('released_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('released_at');
            $table->json('report_snapshot');
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['result_id', 'release_number']);
            $table->index(['released_by', 'released_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('result_releases');
    }
};
