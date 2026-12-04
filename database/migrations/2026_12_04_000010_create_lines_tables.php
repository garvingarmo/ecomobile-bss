<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lines activated in the BSS (owner, Dec 4 2026: test lines first; today's Telgoo5 lines stay in Telgoo5) and their
 * history. A line keeps the EcoMobile plan the customer pays for (plan_id) apart from the plan it has at the carrier
 * (carrier_plan_id: 888 while suspended), and its home billing code apart from the code it has now (decisions 32, 33).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('carrier_id')->constrained();
            $table->foreignId('plan_id')->constrained();                                   // the EcoMobile plan expected / paid for
            $table->foreignId('carrier_plan_id')->nullable()->constrained();               // the plan at the carrier now
            $table->foreignId('home_billing_code_id')->nullable()->constrained('carrier_billing_codes');
            $table->foreignId('billing_code_id')->nullable()->constrained('carrier_billing_codes');   // the code at the carrier now
            $table->string('msisdn', 15)->nullable()->unique();
            $table->string('iccid', 22)->index();
            $table->string('zip', 10);
            $table->string('status', 16)->default('activating');   // activating, active, suspended, deactivated, failed
            $table->boolean('hotlined')->default(false);
            $table->timestamp('paid_through')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->string('attention', 255)->nullable();           // a problem staff must look at (urgent when the code is at stake)
            $table->string('label', 100)->nullable();               // e.g. "Test line"
            $table->string('created_by', 150);
            $table->timestamps();
            $table->index(['status', 'paid_through']);
        });

        Schema::create('line_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('line_id')->constrained()->cascadeOnDelete();
            $table->string('event', 40);          // activated, suspended, restored, renewed, plan_changed, code_changed, step_failed, alert
            $table->string('summary', 255);
            $table->json('detail')->nullable();   // carrier call, outcome, transaction ID, codes and plans before / after
            $table->string('by', 150);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['line_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('line_events');
        Schema::dropIfExists('lines');
    }
};
