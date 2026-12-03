<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The systems allowed to call the BSS API: the dealer portal, My Account, self-activation, ... */
    public function up(): void
    {
        Schema::create('channels', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();      // portal, myaccount, activate
            $table->string('name', 100);
            $table->string('key_id', 40)->unique();    // sent in X-Key-Id, not secret
            $table->text('secret');                    // encrypted with APP_KEY; signs requests, never sent
            $table->boolean('active')->default(true);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('channels');
    }
};
