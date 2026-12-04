<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Billing code rules per service (owner, Dec 4 2026): voice, text and data are each unlimited, an included amount,
 * part of a shared allowance (e.g. PWG's MB + minutes "units"), pay per use or not available. The per-service rate
 * (micro-dollars) is the price per use, or per unit over that service's own included amount. The shared allowance
 * keeps its own amount and overage. Existing codes are converted; unit / unlimited_talk / unlimited_text go. Tiers go too: each
 * Option 2 data size and each Option 3 tier is its own PWG billing code (owner, Dec 4 2026).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('carrier_billing_codes', function (Blueprint $table) {
            $table->string('talk_mode', 10)->nullable()->after('pooled');   // unlimited, included, shared, per_use, none
            $table->unsignedInteger('talk_included')->nullable()->after('talk_mode');   // minutes
            $table->string('text_mode', 10)->nullable()->after('talk_included');
            $table->unsignedInteger('text_included')->nullable()->after('text_mode');   // texts
            $table->string('data_mode', 10)->nullable()->after('text_included');
            $table->unsignedInteger('data_included')->nullable()->after('data_mode');   // MB
        });
        Schema::table('carrier_billing_codes', function (Blueprint $table) {
            $table->renameColumn('included_units', 'shared_units');
            $table->renameColumn('overage_micros', 'shared_overage_micros');
        });

        foreach (DB::table('carrier_billing_codes')->get() as $c) {
            $rate = fn ($micros) => $micros !== null ? 'per_use' : null;
            $set = [
                'talk_mode' => $c->unlimited_talk ? 'unlimited' : $rate($c->rate_minute_micros),
                'text_mode' => $c->unlimited_text ? 'unlimited' : $rate($c->rate_text_micros),
                'data_mode' => $rate($c->rate_mb_micros),
            ];
            if ($c->unit === 'units') {                  // MB and minutes counted together
                $set['talk_mode'] = 'shared';
                $set['data_mode'] = 'shared';
            } elseif ($c->unit === 'mb') {               // data allowance of its own
                $set += ['data_included' => $c->shared_units, 'rate_mb_micros' => $c->shared_overage_micros,
                    'shared_units' => null, 'shared_overage_micros' => null];
                $set['data_mode'] = 'included';
            }
            DB::table('carrier_billing_codes')->where('id', $c->id)->update($set);
        }

        Schema::table('carrier_billing_codes', function (Blueprint $table) {
            $table->dropColumn(['unit', 'unlimited_talk', 'unlimited_text', 'tiers']);
        });
    }

    public function down(): void
    {
        Schema::table('carrier_billing_codes', function (Blueprint $table) {
            $table->string('unit', 10)->nullable()->after('pooled');
            $table->boolean('unlimited_talk')->default(false)->after('unit');
            $table->boolean('unlimited_text')->default(false)->after('unlimited_talk');
            $table->json('tiers')->nullable()->after('min_arpu_cents');
        });
        foreach (DB::table('carrier_billing_codes')->get() as $c) {
            DB::table('carrier_billing_codes')->where('id', $c->id)->update([
                'unit' => $c->talk_mode === 'shared' || $c->data_mode === 'shared' ? 'units' : ($c->data_mode === 'included' ? 'mb' : null),
                'unlimited_talk' => $c->talk_mode === 'unlimited', 'unlimited_text' => $c->text_mode === 'unlimited',
                'shared_units' => $c->data_mode === 'included' ? $c->data_included : $c->shared_units,
            ]);
        }
        Schema::table('carrier_billing_codes', function (Blueprint $table) {
            $table->renameColumn('shared_units', 'included_units');
            $table->renameColumn('shared_overage_micros', 'overage_micros');
            $table->dropColumn(['talk_mode', 'talk_included', 'text_mode', 'text_included', 'data_mode', 'data_included']);
        });
    }
};
