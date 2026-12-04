<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A plan's own lifecycle values (owner, Dec 4 2026: the Settings are defaults for all plans; a plan can have its own).
 * Null = the company default (Settings → Plans and lifecycle). grace_days was already per plan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->unsignedSmallInteger('number_retention_days')->nullable()->after('after_grace_status');
            $table->unsignedInteger('reactivation_fee_cents')->nullable()->after('number_retention_days');
            $table->unsignedSmallInteger('reminder_days')->nullable()->after('reactivation_fee_cents');
        });
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn(['number_retention_days', 'reactivation_fee_cents', 'reminder_days']);
        });
    }
};
