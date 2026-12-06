<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keys entered in Settings → Integrations (owner, Dec 6 2026: "add the key from the portal, no server login").
 * `secrets` is encrypted with APP_KEY (ENV name => value); `secrets_meta` keeps only length, who and when per key.
 * A key entered here overrides .env; removing it falls back to .env.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('integrations', function (Blueprint $table) {
            $table->text('secrets')->nullable()->after('info');
            $table->json('secrets_meta')->nullable()->after('secrets');
        });
    }

    public function down(): void
    {
        Schema::table('integrations', function (Blueprint $table) {
            $table->dropColumn(['secrets', 'secrets_meta']);
        });
    }
};
