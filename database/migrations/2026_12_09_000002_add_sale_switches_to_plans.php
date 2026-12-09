<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Per plan (the BSS is the one place for plans, owner Dec 9 2026): sold for new numbers, sold for port-ins (the portal's activation / port-in switches). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->boolean('allow_new')->default(true)->after('in_activation_wizard');
            $table->boolean('allow_port_in')->default(true)->after('allow_new');
        });
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn(['allow_new', 'allow_port_in']);
        });
    }
};
