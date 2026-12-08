<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customer accounts, step 1 (docs/accounts-design.md, owner Dec 8 2026): account fields, contacts, addresses and the
 * account wallet with its ledger. Existing customers keep everything: the account holder and service address stay on
 * the customer; contacts and addresses add authorized users and billing / shipping addresses.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('type', 12)->default('individual')->after('account_number');   // individual, business
            $table->string('business_name', 120)->nullable()->after('type');
            $table->text('port_out_pin')->nullable()->after('pin');                       // encrypted
            $table->string('dealer_ref', 40)->nullable();                                 // the selling dealer (store)
            $table->string('store_ref', 40)->nullable();
            $table->string('language', 5)->default('en');
            $table->boolean('autopay')->default(false);
            $table->bigInteger('wallet_cents')->default(0);                               // = the ledger's last balance
        });
        Schema::create('account_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('role', 16)->default('authorized');   // authorized (the holder is the customer itself)
            $table->string('first_name', 60);
            $table->string('last_name', 60);
            $table->string('phone', 10)->nullable();
            $table->string('email', 150)->nullable();
            $table->boolean('sms_opt_in')->default(false);
            $table->boolean('email_opt_in')->default(false);
            $table->string('created_by', 150);
            $table->timestamps();
        });
        Schema::create('account_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 12);                 // billing, shipping (service = the customer's own address)
            $table->string('address1', 100);
            $table->string('address2', 100)->nullable();
            $table->string('city', 60);
            $table->string('state', 2);
            $table->string('zip', 5);
            $table->timestamps();
            $table->unique(['customer_id', 'kind']);
        });
        Schema::create('wallet_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('line_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 6);                  // credit, debit
            $table->string('type', 20);                 // payment, pin, refund, adjustment, reversal / activation, renewal, plan_change, restore, fee, refund_out
            $table->unsignedInteger('amount_cents');
            $table->bigInteger('balance_cents');        // after this entry
            $table->string('reference', 80)->nullable(); // the caller's own (idempotent per account)
            $table->string('channel', 20);              // staff, portal, myaccount, system, autopay
            $table->string('method', 20)->nullable();   // payments: cash, card, wallet, pin, other
            $table->string('note', 255)->nullable();
            $table->string('by', 150);
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['customer_id', 'reference']);
            $table->index(['customer_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wallet_entries');
        Schema::dropIfExists('account_addresses');
        Schema::dropIfExists('account_contacts');
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['type', 'business_name', 'port_out_pin', 'dealer_ref', 'store_ref', 'language', 'autopay', 'wallet_cents']);
        });
    }
};
