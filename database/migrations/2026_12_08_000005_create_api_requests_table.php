<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BSS API for the dealer portal (step 6, docs/api-v1.md): each order or top-up carries the caller's own reference; the
 * same reference again returns the first answer instead of doing it twice (a retry after a timeout never double-activates
 * or double-tops-up).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('channel_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);                  // order, top_up
            $table->string('reference', 64);
            $table->string('state', 12)->default('running');   // running, done
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->json('response')->nullable();
            $table->timestamps();
            $table->unique(['channel_id', 'kind', 'reference']);
        });
        Schema::table('orders', function (Blueprint $table) {
            $table->string('reference', 64)->nullable()->after('dealer_ref');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('reference');
        });
        Schema::dropIfExists('api_requests');
    }
};
