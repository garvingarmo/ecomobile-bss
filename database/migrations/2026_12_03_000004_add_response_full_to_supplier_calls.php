<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Owner, Dec 3 2026: keep all information the aggregator returns. The full answer (PUKs included) is kept
     * encrypted with APP_KEY; `response` stays the masked copy for everyday viewing.
     */
    public function up(): void
    {
        Schema::table('supplier_calls', function (Blueprint $table) {
            $table->longText('response_full')->nullable()->after('response');
        });
    }

    public function down(): void
    {
        Schema::table('supplier_calls', function (Blueprint $table) {
            $table->dropColumn('response_full');
        });
    }
};
