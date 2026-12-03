<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The standard carrier record (docs/carrier-structure.md): identity and status, environments, settings, functions,
 * carrier plans with cost history, features (SOCs), and the request queue. Secrets never go in these tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carriers', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();             // pwg, 321, bc (= config/suppliers.php key)
            $table->string('name', 100);
            $table->string('kind', 20)->default('mvna');      // mvna, iot, direct
            $table->json('networks');                         // ["tmo"]
            $table->string('handled_by', 10)->default('bss'); // bss, telgoo5
            $table->string('status', 12)->default('planned'); // planned, onboarding, sandbox, live, paused, retired
            $table->string('environment', 10)->default('live'); // sandbox, live (the active one)
            $table->json('settings')->nullable();             // timeouts, retries, rate limit, port-in cancel days, breaker
            $table->json('contacts')->nullable();
            $table->text('notes')->nullable();
            $table->date('go_live_on')->nullable();
            // circuit breaker (carrier API reachable?)
            $table->string('circuit', 6)->default('closed');  // closed (OK), open (down)
            $table->unsignedInteger('failures_in_row')->default(0);
            $table->timestamp('circuit_opened_at')->nullable();
            $table->timestamp('last_ok_at')->nullable();
            $table->timestamps();
        });

        Schema::create('carrier_environments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('carrier_id')->constrained()->cascadeOnDelete();
            $table->string('name', 10);                       // sandbox, live
            $table->string('base_url', 255)->nullable();
            $table->string('credential_names', 255)->nullable(); // e.g. "SUPPLIER_PWG_* (.env)": names only, never values
            $table->boolean('ip_registered')->default(false);
            $table->boolean('verify_tls')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['carrier_id', 'name']);
        });

        Schema::create('carrier_functions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('carrier_id')->constrained()->cascadeOnDelete();
            $table->string('function', 40);                   // standard BSS function, e.g. sim_status, activate
            $table->string('carrier_call', 150)->nullable();  // the carrier's own call name(s)
            $table->boolean('offered')->default(true);        // the carrier has it
            $table->boolean('enabled')->default(false);       // EcoMobile uses it
            $table->boolean('async')->default(false);
            $table->boolean('changes')->default(false);       // changes something: never retried blindly
            $table->string('notes', 255)->nullable();
            $table->timestamps();
            $table->unique(['carrier_id', 'function']);
        });

        Schema::create('carrier_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('carrier_id')->constrained()->cascadeOnDelete();
            $table->string('code', 60);                       // PWG plan ID, 321 plan_soc, BlueConnects plan code
            $table->string('name', 150);
            $table->string('status', 12)->default('unconfirmed'); // unconfirmed, live, retired
            $table->unsignedInteger('data_mb')->nullable();   // total data
            $table->unsignedInteger('high_speed_mb')->nullable();
            $table->unsignedInteger('hotspot_mb')->nullable();
            $table->unsignedInteger('talk_minutes')->nullable();
            $table->unsignedInteger('texts')->nullable();
            $table->boolean('unlimited_talk')->default(false);
            $table->boolean('unlimited_text')->default(false);
            $table->boolean('unlimited_data')->default(false);
            $table->boolean('international')->default(false);
            $table->unsignedSmallInteger('validity_days')->nullable();
            $table->boolean('carrier_enforces_expiry')->nullable(); // PWG / BlueConnects yes; 321 to confirm
            $table->boolean('esim_allowed')->default(true);
            $table->boolean('byod_allowed')->default(true);
            $table->boolean('pool_capable')->default(false);
            $table->string('balances_at_renewal', 12)->nullable(); // reset, carry_over (as the carrier plan works)
            $table->string('area_limits', 255)->nullable();
            $table->json('raw')->nullable();                  // as received from the carrier's plan list
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['carrier_id', 'code']);
        });

        Schema::create('carrier_plan_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('carrier_plan_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('monthly_cents');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->string('set_by', 150);
            $table->string('note', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['carrier_plan_id', 'effective_from']);
        });

        Schema::create('carrier_features', function (Blueprint $table) {
            $table->id();
            $table->foreignId('carrier_id')->constrained()->cascadeOnDelete();
            $table->string('code', 60);                       // SOC / feature code
            $table->string('name', 150);
            $table->string('kind', 30)->nullable();           // wifi_calling, hotspot, intl_calling, voicemail, roaming_block, throttle, other
            $table->boolean('default_on')->default(false);
            $table->json('needs')->nullable();                // e.g. ["e911_address"]
            $table->json('excludes')->nullable();             // feature codes it cannot be with
            $table->string('order_rule', 255)->nullable();    // e.g. "send OFF then ON to change the address"
            $table->unsignedInteger('monthly_cents')->nullable();
            $table->string('status', 12)->default('live');
            $table->timestamps();
            $table->unique(['carrier_id', 'code']);
        });

        Schema::create('carrier_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('carrier', 20);
            $table->string('function', 40);
            $table->text('payload');                          // encrypted (arguments may hold personal data)
            $table->string('sequence_key', 100)->nullable();  // e.g. "line:9045550101": requests with the same key go in order
            $table->string('order_ref', 100)->nullable();
            $table->string('status', 10)->default('waiting'); // waiting, sending, done, refused, unclear, expired, cancelled
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('not_before')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('wait_reason', 100)->nullable();   // paused, carrier down, rate limit, earlier request
            $table->json('result')->nullable();               // outcome, neutral data, error (no secrets)
            $table->string('transaction_id', 64)->nullable(); // last call's ID (supplier_calls)
            $table->string('created_by', 150);
            $table->string('resolved_by', 150)->nullable();
            $table->timestamp('done_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'carrier', 'id']);
            $table->index(['sequence_key', 'id']);
        });
    }

    public function down(): void
    {
        foreach (['carrier_requests', 'carrier_features', 'carrier_plan_costs', 'carrier_plans', 'carrier_functions', 'carrier_environments', 'carriers'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
