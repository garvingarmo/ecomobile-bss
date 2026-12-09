<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Telgoo5's customer ID and account number are looked up for every line copied or refreshed (62,000+ customers). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->index('t5_customer_id');
            $table->index('t5_account_number');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropIndex(['t5_customer_id']);
            $table->dropIndex(['t5_account_number']);
        });
    }
};
