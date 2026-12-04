<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wi-Fi Calling on each line (owner, Dec 4 2026): on / off as last known (null: not known), and the line's own E911
 * address (street1, street2, city, state, zip), which starts as the account's service address and can be changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lines', function (Blueprint $table) {
            $table->string('wifi_calling', 8)->nullable()->after('hotlined');
            $table->json('e911')->nullable()->after('wifi_calling');
        });
    }

    public function down(): void
    {
        Schema::table('lines', function (Blueprint $table) {
            $table->dropColumn(['wifi_calling', 'e911']);
        });
    }
};
