<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * International calling through NetworkIP (owner, Dec 9 2026): every line has a NetworkIP PIN in its profile, used or not,
 * linked to the line's phone number (re-linked when the number changes). International calling top-ups are Unlimited,
 * PayGo or Promo (plans.ild_kind).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ild_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('line_id')->unique()->constrained()->cascadeOnDelete();
            $table->text('pin')->nullable();                       // encrypted: the NetworkIP PIN (account)
            $table->string('registered_msisdn', 10)->nullable();   // the number linked to the PIN at NetworkIP
            $table->string('status', 12)->default('pending');      // pending, active, failed
            $table->string('last_error', 255)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_try_at')->nullable()->index();
            $table->timestamps();
        });
        Schema::table('plans', function (Blueprint $table) {
            $table->string('ild_kind', 10)->nullable()->after('addon_type');   // unlimited, paygo, promo (international calling top-ups)
        });
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn('ild_kind');
        });
        Schema::dropIfExists('ild_accounts');
    }
};
