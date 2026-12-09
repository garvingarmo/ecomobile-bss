<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Data top-ups and add-ons as products next to plans (docs/plan-structure.md "Kind"; owner, Dec 9 2026: My Account sells
 * data top-ups from the BSS). kind: plan (default) or addon. addon_validity: period (ends with the line's plan period) or
 * days (cycle_days from purchase).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->string('kind', 10)->default('plan')->index()->after('code');
            $table->string('addon_validity', 10)->nullable()->after('kind');
        });
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->dropIndex(['kind']);
            $table->dropColumn(['kind', 'addon_validity']);
        });
    }
};
