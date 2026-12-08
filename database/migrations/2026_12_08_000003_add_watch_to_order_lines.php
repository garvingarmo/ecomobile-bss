<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The order watch (docs/portal-activation-spec.md, step 2): when each waiting or checking line is checked next. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_lines', function (Blueprint $table) {
            $table->unsignedInteger('checks')->default(0)->after('message');
            $table->timestamp('next_check_at')->nullable()->index()->after('checks');
            $table->timestamp('alerted_at')->nullable()->after('next_check_at');
        });
    }

    public function down(): void
    {
        Schema::table('order_lines', function (Blueprint $table) {
            $table->dropColumn(['checks', 'next_check_at', 'alerted_at']);
        });
    }
};
