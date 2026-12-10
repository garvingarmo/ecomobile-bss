<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How a plan's new lines are activated (owner, Dec 10 2026): through Telgoo5 or directly with the carrier, chosen on
 * the plan. Existing plans: Telgoo5 when they have a Telgoo5 code, otherwise the carrier directly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->string('activate_via', 10)->nullable()->after('t5_plan_code');
        });
        DB::table('plans')->where('kind', 'plan')->whereNotNull('t5_plan_code')->where('t5_plan_code', '!=', '')->update(['activate_via' => 'telgoo5']);
        DB::table('plans')->where('kind', 'plan')->whereNull('activate_via')->update(['activate_via' => 'carrier']);
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn('activate_via');
        });
    }
};
