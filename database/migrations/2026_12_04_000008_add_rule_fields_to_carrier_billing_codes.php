<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Billing code rules as data (owner, Dec 4 2026), for cost estimates and the weekly optimization. Rates in micro-dollars
 * (millionths: $0.005 = 5000, $0.0175 = 17500). The written rules (rules) stay as the carrier states them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('carrier_billing_codes', function (Blueprint $table) {
            $table->boolean('pooled')->default(false)->after('status');
            $table->string('unit', 10)->nullable()->after('pooled');                  // units (MB + minutes), mb
            $table->unsignedInteger('included_units')->nullable()->after('unit');      // per line per cycle (pooled: per subscriber)
            $table->boolean('unlimited_talk')->default(false)->after('included_units');
            $table->boolean('unlimited_text')->default(false)->after('unlimited_talk');
            $table->unsignedInteger('overage_micros')->nullable()->after('unlimited_text');      // per unit over the allowance
            $table->unsignedInteger('rate_minute_micros')->nullable()->after('overage_micros');  // per-use codes
            $table->unsignedInteger('rate_text_micros')->nullable()->after('rate_minute_micros');
            $table->unsignedInteger('rate_mb_micros')->nullable()->after('rate_text_micros');
            $table->unsignedInteger('min_arpu_cents')->nullable()->after('rate_mb_micros');
            $table->json('tiers')->nullable()->after('min_arpu_cents');                          // [{units, mrc_cents, overage_micros}]
        });
    }

    public function down(): void
    {
        Schema::table('carrier_billing_codes', function (Blueprint $table) {
            $table->dropColumn(['pooled', 'unit', 'included_units', 'unlimited_talk', 'unlimited_text', 'overage_micros',
                'rate_minute_micros', 'rate_text_micros', 'rate_mb_micros', 'min_arpu_cents', 'tiers']);
        });
    }
};
