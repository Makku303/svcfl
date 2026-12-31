<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('result_delivery_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('result_id')->constrained('results')->restrictOnDelete();
            $table->foreignId('result_release_id')->constrained('result_releases')->restrictOnDelete();
            $table->uuid('delivery_reference');
            $table->uuid('attempt_reference')->unique();
            $table->unsignedInteger('attempt_number');
            $table->string('channel', 100);
            $table->string('status', 20);
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('recipient_identity_check_method', 100)->nullable();
            $table->string('idempotency_key', 100)->nullable();
            $table->timestamp('attempted_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('next_retry_at')->nullable();
            $table->string('failure_reason', 255)->nullable();
            $table->timestamps();

            $table->unique(['delivery_reference', 'attempt_number']);
            $table->unique(['result_release_id', 'attempt_reference']);
            $table->unique('idempotency_key');
            $table->index(['result_id', 'status']);
            $table->index(['status', 'next_retry_at']);
            $table->index('idempotency_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('result_delivery_attempts');
    }
};
