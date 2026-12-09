<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One profile for every customer (owner, Dec 9 2026): a line run by Telgoo5 keeps what Telgoo5 last said about it that the
 * BSS has no column for (plan name and code, wallet, renewal price, line status, family), refreshed when the profile opens.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lines', function (Blueprint $table) {
            $table->json('t5_data')->nullable()->after('t5_diff');
        });
    }

    public function down(): void
    {
        Schema::table('lines', fn (Blueprint $table) => $table->dropColumn('t5_data'));
    }
};
