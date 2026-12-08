<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Port-ins (owner, Dec 8 2026: "set up our porting system"): a number brought from another carrier onto a BSS line.
 * The old carrier's account number and PIN are encrypted and erased once the port is finished or cancelled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('port_ins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('line_id')->constrained()->cascadeOnDelete();
            $table->foreignId('carrier_id')->constrained();
            $table->string('msisdn', 10)->index();
            $table->string('status', 24)->index();       // pending, confirmed, delayed, resolution_required, completed, cancelled, failed
            $table->string('carrier_status', 191)->nullable();   // the carrier's own words
            $table->text('old_account')->nullable();     // encrypted; erased when finished
            $table->text('old_pin')->nullable();         // encrypted; erased when finished
            $table->string('first_name', 60);
            $table->string('last_name', 60);
            $table->json('billing');                     // street1, street2, city, state, zip on the old account
            $table->string('authorized_by', 120);
            $table->string('order_id', 40)->nullable();  // the carrier's port order, when it gives one
            $table->boolean('pay_on_completion')->default(true);
            $table->unsignedInteger('checks')->default(0);
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('created_by', 150);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('port_ins');
    }
};
