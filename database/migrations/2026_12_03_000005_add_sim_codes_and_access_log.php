<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Owner, Dec 3 2026: SIM codes (PIN / PUK) must be available to EcoMobile's team when needed, for every carrier.
     * Kept encrypted (APP_KEY) on the SIM; every time staff read them is recorded in sensitive_access_log.
     */
    public function up(): void
    {
        Schema::table('sims', function (Blueprint $table) {
            $table->text('pin1')->nullable()->after('imsi');
            $table->text('puk1')->nullable()->after('pin1');
            $table->text('pin2')->nullable()->after('puk1');
            $table->text('puk2')->nullable()->after('pin2');
        });

        Schema::create('sensitive_access_log', function (Blueprint $table) {
            $table->id();
            $table->string('subject_type', 30);  // sim, supplier_call, ...
            $table->string('subject_ref', 100);  // e.g. the ICCID (last 4 only) or the call ID
            $table->string('what', 60);          // sim_codes, full_answer, ...
            $table->string('by', 100);
            $table->string('reason', 255);
            $table->string('source', 30);        // inventory, live, call_log
            $table->timestamp('created_at')->useCurrent();

            $table->index(['subject_type', 'subject_ref']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sensitive_access_log');
        Schema::table('sims', function (Blueprint $table) {
            $table->dropColumn(['pin1', 'puk1', 'pin2', 'puk2']);
        });
    }
};
