<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EcoMobile plan management (docs/plan-structure.md): the plans EcoMobile sells, their price history (never edited),
 * state prices, multi-line discounts, carrier mappings, change history; fallback tax rules; the ZIP service area.
 * Money in cents.
 */
return new class extends Migration
{
    private const TABLES = ['service_zips', 'tax_rules', 'plan_changes', 'plan_carrier_mappings', 'plan_line_discounts', 'plan_state_prices', 'plan_prices', 'plans'];

    public function up(): void
    {
        // MySQL can't roll back CREATE TABLE: a failed first run (Dec 4 2026, publish_status too narrow) left some of
        // these tables behind. Remove leftovers, but only empty ones; a table with rows stops the migration instead.
        foreach (self::TABLES as $t) {
            if (Schema::hasTable($t)) {
                if (DB::table($t)->exists()) {
                    throw new RuntimeException("Table {$t} already exists and has rows; not touching it.");
                }
                Schema::drop($t);
            }
        }

        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();                 // internal code, capitals
            $table->string('internal_name', 150);
            $table->string('name', 150);                          // the name dealers and customers see
            $table->string('badge', 40)->nullable();
            $table->text('description')->nullable();
            $table->string('plan_type', 20);                      // talk_text_data, data_only, talk_text, other
            $table->string('service_type', 10)->default('prepaid'); // prepaid, postpaid
            $table->string('account_type', 12)->default('single'); // single, family (shared balance), multi_line
            $table->string('group', 20)->default('regular');      // regular, visitor, talk_text, verification
            $table->string('status', 10)->default('draft');       // draft, active, hidden, retired
            $table->unsignedSmallInteger('display_order')->default(100);
            $table->unsignedSmallInteger('max_lines')->default(1);
            $table->json('networks');                             // ["tmo"]
            // allowances
            $table->boolean('unlimited_talk')->default(false);
            $table->boolean('unlimited_text')->default(false);
            $table->boolean('unlimited_data')->default(false);
            $table->unsignedInteger('talk_minutes')->nullable();
            $table->unsignedInteger('texts')->nullable();
            $table->unsignedInteger('data_mb')->nullable();
            $table->unsignedInteger('high_speed_mb')->nullable();
            $table->string('after_high_speed', 40)->nullable();  // e.g. "128 kbps"
            $table->unsignedInteger('hotspot_mb')->nullable();
            $table->boolean('international')->default(false);
            $table->boolean('roaming')->default(false);
            $table->string('cycle_type', 6)->default('days');     // days, month
            $table->unsignedSmallInteger('cycle_days')->default(30);
            // availability
            $table->json('states')->nullable();                   // null = every state
            $table->json('channels');                             // portal, myaccount, activate, api, csr, ivr, app
            $table->boolean('in_activation_wizard')->default(true);
            $table->boolean('esim_allowed')->default(true);
            $table->boolean('physical_allowed')->default(true);
            $table->boolean('byod_only')->default(false);
            $table->json('seller_roles')->nullable();             // null = every role
            // lifecycle (null = company default from Settings)
            $table->boolean('auto_renew_allowed')->default(true);
            $table->boolean('autopay_allowed')->default(true);
            $table->unsignedSmallInteger('grace_days')->nullable();
            $table->string('grace_status', 10)->nullable();       // active, suspended
            $table->string('after_grace_status', 12)->nullable(); // suspended, deactivated
            $table->foreignId('fallback_plan_id')->nullable()->constrained('plans')->nullOnDelete();
            $table->boolean('notifications')->default(true);
            $table->unsignedSmallInteger('max_cycles_per_customer')->nullable(); // e.g. 2 for a visitor plan
            $table->unsignedSmallInteger('advance_months_max')->default(1);       // buy N periods ahead
            $table->unsignedSmallInteger('advance_discount_pct')->default(0);
            $table->unsignedInteger('autopay_discount_card_cents')->default(0);
            $table->unsignedInteger('autopay_discount_bank_cents')->default(0);
            // tax
            $table->string('tax_mode', 8)->nullable();           // included, added (null = company setting)
            $table->string('tax_product_code', 40)->nullable();  // the tax service's code for this service
            $table->boolean('regulatory_fee')->default(true);
            $table->timestamps();
        });

        Schema::create('plan_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('price_cents');
            $table->unsignedInteger('activation_fee_cents')->default(0);
            $table->unsignedInteger('sim_fee_cents')->default(0);
            $table->unsignedInteger('first_line_cents')->nullable();   // family / multi-line; null = price
            $table->unsignedInteger('extra_line_cents')->nullable();   // null = first line price
            $table->dateTime('effective_from');
            $table->dateTime('effective_to')->nullable();
            $table->string('existing_lines', 14)->default('next_renewal'); // immediate, next_renewal (owner, Dec 3 2026)
            $table->string('set_by', 150);
            $table->string('reason', 255);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['plan_id', 'effective_from']);
        });

        Schema::create('plan_state_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained()->cascadeOnDelete();
            $table->char('state', 2);
            $table->unsignedInteger('price_cents');
            $table->unsignedInteger('activation_fee_cents')->nullable(); // null = the plan's
            $table->unsignedInteger('sim_fee_cents')->nullable();
            $table->dateTime('effective_from');
            $table->dateTime('effective_to')->nullable();
            $table->string('set_by', 150);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['plan_id', 'state', 'effective_from']);
        });

        Schema::create('plan_line_discounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('line_count');           // discount applies when the account has this many lines or more
            $table->unsignedInteger('discount_cents');             // per line
            $table->timestamps();
            $table->unique(['plan_id', 'line_count']);
        });

        Schema::create('plan_carrier_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained()->cascadeOnDelete();
            $table->foreignId('carrier_id')->constrained();
            $table->foreignId('carrier_plan_id')->constrained();
            $table->string('billing_code', 40)->nullable();
            $table->json('features')->nullable();                 // carrier feature codes added at activation
            $table->boolean('esim_route')->default(false);        // eSIM orders of this plan on this network go here
            $table->dateTime('effective_from');
            $table->dateTime('effective_to')->nullable();
            $table->string('publish_status', 16)->default('not_published'); // not_published, published, failed, manual
            $table->string('notes', 255)->nullable();
            $table->timestamps();
            $table->index(['plan_id', 'carrier_id']);
        });

        Schema::create('plan_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained()->cascadeOnDelete();
            $table->string('what', 60);                           // created, details, price, state_price, mapping, discounts, status, cloned
            $table->json('changes')->nullable();                  // field => [old, new]
            $table->string('by', 150);
            $table->string('reason', 255);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['plan_id', 'id']);
        });

        // Fallback tax rules (owner, Dec 4 2026): used only when the tax service cannot answer.
        Schema::create('tax_rules', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('level', 8);                           // federal, state, local
            $table->json('states')->nullable();                   // null = every state
            $table->unsignedInteger('rate_ppm')->nullable();      // parts per million: 6.625 % = 66250 … or
            $table->unsignedInteger('amount_cents')->nullable();  // a fixed amount per charge
            $table->string('charged_on', 16)->default('plan_price'); // plan_price, activation_fee, all
            $table->json('plan_ids')->nullable();                 // null = every plan
            $table->dateTime('effective_from');
            $table->dateTime('effective_to')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('service_zips', function (Blueprint $table) {
            $table->char('zip', 5)->primary();
            $table->string('city', 80)->nullable();
            $table->char('state', 2);
            $table->string('county', 80)->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->index(['state', 'active']);
        });
    }

    public function down(): void
    {
        foreach (self::TABLES as $t) {
            Schema::dropIfExists($t);
        }
    }
};
