<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Receipts and notices sent to customers (owner, Dec 14 2026): one row per channel, with what happened (sent, skipped,
 * failed, waiting for an SMS provider). The key makes each notice unique (never sent twice).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('line_id')->nullable();
            $table->string('event', 30);
            $table->string('channel', 8);                 // email, sms
            $table->string('key', 120);
            $table->string('to', 150)->nullable();
            $table->string('subject', 150)->nullable();
            $table->text('body');                         // the text sent (or to send)
            $table->string('status', 12);                 // sent, skipped, failed, waiting
            $table->string('reason', 255)->nullable();
            $table->timestamps();
            $table->unique(['key', 'channel']);
            $table->index(['customer_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_notices');
    }
};
