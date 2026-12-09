<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Top-ups (owner, Dec 9 2026): their type (data, international calling, other). "Free" is not a kind of top-up: any top-up
 * can be given free by staff, skipping payment (recorded with the reason on the line). Linked top-ups: a plan brings them free, at activation and at
 * every renewal (Telgoo5's "connected plans"; e.g. international calling with certain plans).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->string('addon_type', 12)->default('data')->after('addon_validity');     // data, ild, service (third-party, e.g. handset insurance), other
        });
        Schema::create('plan_linked_addons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained()->cascadeOnDelete();                 // the plan
            $table->foreignId('addon_id')->constrained('plans')->cascadeOnDelete();         // the top-up it brings
            $table->string('given', 20)->default('activation_renewal');                     // activation_renewal, activation
            $table->timestamps();
            $table->unique(['plan_id', 'addon_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_linked_addons');
        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn('addon_type');
        });
    }
};
