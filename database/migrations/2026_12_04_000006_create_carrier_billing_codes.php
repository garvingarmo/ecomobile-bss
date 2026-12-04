<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A carrier's billing codes (PWG "cost plans", owner Dec 4 2026): the wholesale cost is tied to each line (MDN/SIM)
 * through its billing code, not to the plan. Each code has its own rules and a monthly rate (history kept).
 * New lines get the carrier's default code at activation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carrier_billing_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('carrier_id')->constrained();
            $table->string('code', 40);                          // e.g. M05825POOL
            $table->string('name', 100);                         // the carrier's name, e.g. "MRC $8.25"
            $table->string('status', 10)->default('live');      // live, retired
            $table->boolean('is_default')->default(false);       // given to new lines at activation (one per carrier)
            $table->text('rules')->nullable();                   // the code's rules, as the carrier states them
            $table->timestamps();
            $table->unique(['carrier_id', 'code']);
        });

        Schema::create('carrier_billing_code_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('carrier_billing_code_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('monthly_cents');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->string('set_by', 150);
            $table->string('note', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['carrier_billing_code_id', 'effective_from'], 'billing_code_costs_code_from_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('carrier_billing_code_costs');
        Schema::dropIfExists('carrier_billing_codes');
    }
};
