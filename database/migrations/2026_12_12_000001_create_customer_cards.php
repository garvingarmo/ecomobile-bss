<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A customer's cards (owner, Dec 12 2026): kept as gateway tokens, never as numbers. Payflow Pro: the PNREF of the card's
 * verification or last approved charge (reference transactions); Stripe: customer + payment method. Plus what staff see:
 * brand, last 4, expiry, billing ZIP. Never a card number or CVV.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('gateway', 12);                       // payflow, stripe
            $table->text('token');                               // encrypted: PNREF / pm_…
            $table->text('customer_token')->nullable();          // encrypted: Stripe cus_…
            $table->string('brand', 20)->nullable();
            $table->char('last4', 4)->nullable();
            $table->unsignedTinyInteger('exp_month')->nullable();
            $table->unsignedSmallInteger('exp_year')->nullable();
            $table->string('name', 100)->nullable();
            $table->string('billing_zip', 10)->nullable();
            $table->boolean('is_primary')->default(false);
            $table->string('t5_card_id', 30)->nullable();       // the same card in Telgoo5 (saved_card_list id)
            $table->string('status', 12)->default('active');    // active, removed
            $table->string('checks', 60)->nullable();            // AVS / CVV answers at verification
            $table->string('added_by', 150);
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->string('removed_by', 150)->nullable();
            $table->timestamps();
            $table->index(['customer_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_cards');
    }
};
