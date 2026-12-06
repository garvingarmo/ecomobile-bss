<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Settings → Integrations (owner, Dec 6 2026): per integration, plain settings that override the server's .env
 * (API address, test / live, timeouts, ...) and its information (account, support contact, portal, notes).
 * Never secrets: keys and passwords stay in .env (security standard).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integrations', function (Blueprint $table) {
            $table->id();
            $table->string('key', 40)->unique();      // pwg, 321, apex, bc, google_maps, turnstile, api_clients
            $table->json('settings')->nullable();     // plain overrides: field => value
            $table->json('info')->nullable();         // account, support_name, support_email, support_phone, portal_url, notes
            $table->string('updated_by', 150)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integrations');
    }
};
