<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Back-office settings (owner, Dec 4 2026): changed on the staff site, every change kept with who and why. */
    public function up(): void
    {
        Schema::create('settings', function (Blueprint $table) {
            $table->string('key', 80)->primary();   // e.g. security.trusted_device_days
            $table->json('value');
            $table->string('updated_by', 150)->nullable();
            $table->timestamps();
        });

        Schema::create('setting_changes', function (Blueprint $table) {
            $table->id();
            $table->string('key', 80);
            $table->json('old_value')->nullable();
            $table->json('new_value');
            $table->string('by', 150);
            $table->string('reason', 255);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['key', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('setting_changes');
        Schema::dropIfExists('settings');
    }
};
