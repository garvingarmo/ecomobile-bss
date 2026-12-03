<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One imported file of SIMs or eSIMs from one aggregator.
        Schema::create('sim_batches', function (Blueprint $table) {
            $table->id();
            $table->string('supplier', 20);          // 321, pwg, bc
            $table->string('network', 10);           // tmo, att
            $table->string('type', 10);              // physical, esim
            $table->string('reference', 100);        // the aggregator's order / batch number, or a name
            $table->string('file_name', 255)->nullable();
            $table->unsignedInteger('rows_in_file');
            $table->unsignedInteger('rows_added');
            $table->unsignedInteger('rows_skipped');
            $table->string('imported_by', 100);
            $table->timestamps();
        });

        Schema::create('sims', function (Blueprint $table) {
            $table->id();
            $table->string('iccid', 22)->unique();
            $table->string('supplier', 20);
            $table->string('network', 10);
            $table->string('type', 10);
            $table->foreignId('sim_batch_id')->constrained('sim_batches');
            $table->string('sku', 60)->nullable();             // the aggregator's product code, as in its file
            $table->string('imsi', 15)->nullable();
            $table->string('status', 12)->default('in_stock'); // in_stock, reserved, used, check, void
            $table->text('activation_code')->nullable();       // eSIM LPA string, encrypted
            $table->uuid('reservation')->nullable();           // token of the order holding it
            $table->string('reserved_for', 100)->nullable();   // order reference
            $table->timestamp('reserved_at')->nullable();
            $table->string('used_by', 100)->nullable();        // line / order reference
            $table->timestamp('used_at')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->index(['supplier', 'type', 'status', 'id']); // next free eSIM
            $table->index(['status', 'reserved_at']);
            $table->index('imsi');
        });

        // Every status change of a SIM: who, why, for which order.
        Schema::create('sim_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sim_id')->constrained('sims');
            $table->string('from_status', 12)->nullable();
            $table->string('to_status', 12);
            $table->string('reason', 255)->nullable();
            $table->string('reference', 100)->nullable();
            $table->string('actor', 100);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['sim_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sim_events');
        Schema::dropIfExists('sims');
        Schema::dropIfExists('sim_batches');
    }
};
