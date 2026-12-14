<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * IdentityAccess (B1-T1): one primary role per staff account plus
     * account lifecycle status and timestamps.
     *
     * role_id is nullable during transition (existing rows such as the
     * seeded Test User have no role until assigned); new accounts created
     * through ManageStaffAccountService always receive a role. The foreign
     * key restricts deletion so a role in use cannot be removed.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('role_id')
                ->nullable()
                ->after('id')
                ->constrained('roles')
                ->restrictOnDelete();
            $table->string('account_status')->default('pending_activation')->after('role_id');
            $table->timestamp('activated_at')->nullable()->after('account_status');
            $table->timestamp('deactivated_at')->nullable()->after('activated_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['role_id']);
            $table->dropColumn(['role_id', 'account_status', 'activated_at', 'deactivated_at']);
        });
    }
};
