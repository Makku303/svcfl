<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasIndex('specimens', 'specimens_status_created_at_index')) {
            Schema::table('specimens', function (Blueprint $table) {
                $table->index(['status', 'created_at'], 'specimens_status_created_at_index');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('specimens', 'specimens_status_created_at_index')) {
            Schema::table('specimens', function (Blueprint $table) {
                $table->dropIndex('specimens_status_created_at_index');
            });
        }
    }
};
