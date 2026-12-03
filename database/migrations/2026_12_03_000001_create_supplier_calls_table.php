<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_calls', function (Blueprint $table) {
            $table->id();
            $table->string('supplier', 20);
            $table->string('operation', 60);
            $table->string('transaction_id', 64)->unique();
            $table->boolean('state_changing');
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('outcome', 10);
            $table->string('error_code', 60)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->json('request')->nullable();
            $table->json('response')->nullable();
            $table->unsignedInteger('duration_ms');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['supplier', 'operation', 'created_at']);
            $table->index(['outcome', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_calls');
    }
};
