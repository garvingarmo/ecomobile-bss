<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Activation orders (owner, Dec 8 2026: copy the dealer portal's activation flows into the BSS, docs/portal-activation-spec.md):
 * one customer, 1–10 lines. lock_key (the SIM, or port:<number>) is unique, so a SIM or number is never in two orders;
 * it is cleared when its line fails.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 16);                   // new (new customer), add (Add a line)
            $table->string('status', 16)->index();        // processing, done, waiting, partial, failed
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->json('customer');                     // name, email, phone, address as entered (no PIN)
            $table->unsignedTinyInteger('line_count');
            $table->unsignedInteger('retail_cents')->default(0);
            $table->boolean('paid')->default(true);       // top-up paid: plans start at once
            $table->string('channel', 20)->default('bss');   // bss (staff), portal (API, later)
            $table->string('dealer_ref', 40)->nullable(); // the portal's dealer, for portal orders (later)
            $table->string('message', 255)->nullable();
            $table->string('created_by', 150);
            $table->timestamps();
        });
        Schema::create('order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('line_no');
            $table->foreignId('carrier_id')->constrained();
            $table->foreignId('plan_id')->constrained();
            $table->unsignedInteger('retail_cents')->default(0);
            $table->boolean('is_esim')->default(false);
            $table->string('iccid', 22)->nullable();
            $table->string('imei', 16)->nullable();
            $table->boolean('is_port')->default(false);
            $table->string('port_number', 10)->nullable();
            $table->string('lock_key', 40)->nullable()->unique();   // SIM or port:<number>; cleared on failure
            $table->boolean('wifi_calling')->default(true);         // wanted
            $table->string('status', 16)->index();        // pending, active, waiting, port_pending, checking, failed, cancelled
            $table->foreignId('line_id')->nullable()->constrained()->nullOnDelete();
            $table->string('msisdn', 10)->nullable();
            $table->string('message', 255)->nullable();
            $table->timestamps();
            $table->unique(['order_id', 'line_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_lines');
        Schema::dropIfExists('orders');
    }
};
