<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every charge of a card on file (owner, Dec 14 2026: Stripe and Payflow charging): the amount, the card, the gateway's
 * reference (Stripe pi_… / Payflow PNREF), the outcome and the wallet entry it paid in; refunds against it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('card_charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_card_id')->constrained()->cascadeOnDelete();
            $table->string('gateway', 12);
            $table->string('reference', 80)->unique();          // ours: one charge per form, never twice
            $table->unsignedInteger('amount_cents');
            $table->string('status', 12)->default('pending');   // pending, succeeded, failed, unknown
            $table->string('gateway_ref', 80)->nullable();      // pi_… / PNREF
            $table->string('message', 255)->nullable();
            $table->unsignedInteger('refunded_cents')->default(0);
            $table->foreignId('wallet_entry_id')->nullable();
            $table->string('note', 200)->nullable();
            $table->string('by', 150);
            $table->timestamps();
            $table->index(['customer_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('card_charges');
    }
};
