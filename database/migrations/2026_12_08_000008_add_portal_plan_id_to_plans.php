<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The dealer portal's own plan ID (its ecoplanid, e.g. 100103) on each BSS plan, so the portal can send either. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->string('portal_plan_id', 20)->nullable()->unique()->after('code');
        });
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->dropUnique(['portal_plan_id']);
            $table->dropColumn('portal_plan_id');
        });
    }
};
