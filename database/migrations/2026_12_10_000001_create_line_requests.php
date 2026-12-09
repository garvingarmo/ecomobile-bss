<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Changes that need a second person (owner, Dec 9 2026, as Maven): a SIM or eSIM swap is asked for by one staff member
 * and approved by another admin before it is sent (SIM-swap fraud). Kept with who asked, who decided and the outcome.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('line_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('line_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);                       // sim_swap, esim_swap
            $table->text('detail')->nullable();                // encrypted: new SIM, reason code
            $table->string('reason', 255);
            $table->foreignId('requested_by')->constrained('users');
            $table->string('status', 12)->default('pending'); // pending, done, failed, rejected, cancelled
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->timestamp('decided_at')->nullable();
            $table->string('outcome', 255)->nullable();
            $table->timestamps();
            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('line_requests');
    }
};
