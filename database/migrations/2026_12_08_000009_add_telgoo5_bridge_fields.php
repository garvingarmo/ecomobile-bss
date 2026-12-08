<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Telgoo5 bridge (docs/telgoo5-bridge.md): who runs a customer and its lines (bss or telgoo5), the Telgoo5 IDs, and the
 * last comparison with Telgoo5 (Telgoo5 wins: the differences wait for staff to take Telgoo5's values).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('managed_by', 10)->default('bss')->index()->after('status');
            $table->string('t5_enrollment_id', 20)->nullable()->index()->after('managed_by');   // the account's main enrollment
            $table->string('t5_customer_id', 30)->nullable()->after('t5_enrollment_id');
        });
        Schema::table('lines', function (Blueprint $table) {
            $table->string('managed_by', 10)->default('bss')->index()->after('status');
            $table->string('t5_enrollment_id', 20)->nullable()->index()->after('managed_by');
            $table->timestamp('t5_checked_at')->nullable()->after('t5_enrollment_id');
            $table->json('t5_diff')->nullable()->after('t5_checked_at');   // field => [bss, telgoo5]; null when in step
        });
    }

    public function down(): void
    {
        Schema::table('lines', function (Blueprint $table) {
            $table->dropIndex(['managed_by']);
            $table->dropIndex(['t5_enrollment_id']);
            $table->dropColumn(['managed_by', 't5_enrollment_id', 't5_checked_at', 't5_diff']);
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->dropIndex(['managed_by']);
            $table->dropIndex(['t5_enrollment_id']);
            $table->dropColumn(['managed_by', 't5_enrollment_id', 't5_customer_id']);
        });
    }
};
