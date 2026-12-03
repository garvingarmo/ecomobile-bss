<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Staff sign-in for the BSS staff site: role, active, two-factor (TOTP), first-sign-in password change. */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 20)->default('csr')->after('password');     // admin, csr, inventory
            $table->boolean('active')->default(true)->after('role');
            $table->text('two_factor_secret')->nullable()->after('active');   // encrypted
            $table->timestamp('two_factor_confirmed_at')->nullable()->after('two_factor_secret');
            $table->boolean('must_change_password')->default(true)->after('two_factor_confirmed_at');
            $table->timestamp('last_login_at')->nullable()->after('must_change_password');
            $table->string('last_login_ip', 45)->nullable()->after('last_login_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['role', 'active', 'two_factor_secret', 'two_factor_confirmed_at', 'must_change_password',
                'last_login_at', 'last_login_ip']);
        });
    }
};
