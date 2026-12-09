<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * New activations through Telgoo5 (docs/telgoo5-bridge.md): a BSS plan's Telgoo5 PLAN_CODE (its plan_id per state comes
 * from Telgoo5's plan_list), and on an order line the Telgoo5 enrollment and the state of its first top-up and eSIM.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->string('t5_plan_code', 40)->nullable()->index()->after('portal_plan_id');
        });
        Schema::table('order_lines', function (Blueprint $table) {
            $table->string('t5_enrollment_id', 20)->nullable()->index()->after('msisdn');
            $table->timestamp('t5_funded_at')->nullable()->after('t5_enrollment_id');      // the first top-up went in (never twice)
            $table->unsignedTinyInteger('t5_topup_tries')->default(0)->after('t5_funded_at');
            $table->unsignedTinyInteger('t5_esim_tries')->default(0)->after('t5_topup_tries');
            $table->timestamp('t5_tried_at')->nullable()->after('t5_esim_tries');
        });
    }

    public function down(): void
    {
        Schema::table('order_lines', function (Blueprint $table) {
            $table->dropIndex(['t5_enrollment_id']);
            $table->dropColumn(['t5_enrollment_id', 't5_funded_at', 't5_topup_tries', 't5_esim_tries', 't5_tried_at']);
        });
        Schema::table('plans', function (Blueprint $table) {
            $table->dropIndex(['t5_plan_code']);
            $table->dropColumn('t5_plan_code');
        });
    }
};
