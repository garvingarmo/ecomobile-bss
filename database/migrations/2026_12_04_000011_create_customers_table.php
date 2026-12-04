<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customer accounts in the BSS (owner, Dec 4 2026): every line belongs to one. Account number EM + 7 digits. The PIN
 * is kept encrypted and shown to staff only on request (logged). What is asked at activation: Settings → Activation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('account_number', 12)->nullable()->unique();
            $table->string('first_name', 60);
            $table->string('last_name', 60);
            $table->string('phone', 10)->nullable()->index();
            $table->string('email', 150)->nullable()->index();
            $table->string('address1', 100)->nullable();
            $table->string('address2', 100)->nullable();
            $table->string('city', 60)->nullable();
            $table->char('state', 2)->nullable();
            $table->string('zip', 10)->nullable();
            $table->text('pin');                                   // encrypted
            $table->string('status', 10)->default('active');       // active, closed
            $table->string('created_by', 150);
            $table->timestamps();
            $table->index(['last_name', 'first_name']);
        });

        Schema::table('lines', function (Blueprint $table) {
            $table->foreignId('customer_id')->nullable()->after('id')->constrained();
        });
    }

    public function down(): void
    {
        Schema::table('lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('customer_id');
        });
        Schema::dropIfExists('customers');
    }
};
