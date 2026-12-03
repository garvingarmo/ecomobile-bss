<?php

namespace App\Console\Commands;

use App\Carriers\CarrierCatalog;
use App\Carriers\Functions;
use App\Models\Carrier;
use App\Models\CarrierEnvironment;
use App\Models\CarrierFunction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Creates the carrier records (PWG, 321, BlueConnects) from their API documents. Dry run unless --apply.
 * Only adds what is missing: a carrier, environment or function already there is never changed.
 */
class CarriersSetup extends Command
{
    protected $signature = 'carriers:setup {--apply : create the missing records; without it nothing is changed}';

    protected $description = 'Create the carrier records from their API documents (dry run unless --apply)';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $this->line($apply ? 'APPLY' : 'DRY RUN (nothing changed; add --apply)');
        $rows = [];

        DB::transaction(function () use ($apply, &$rows) {
            foreach (CarrierCatalog::carriers() as $code => $c) {
                $carrier = Carrier::where('code', $code)->first();
                $rows[] = [$code, 'carrier', $carrier ? 'exists, left as is' : 'add ('.$c['status'].')'];
                if ($carrier === null && $apply) {
                    $carrier = Carrier::create(['code' => $code] + array_diff_key($c, array_flip(['environments', 'functions'])));
                }

                foreach ($c['environments'] as $name => $env) {
                    $exists = $carrier && CarrierEnvironment::where('carrier_id', $carrier->id)->where('name', $name)->exists();
                    if (! $exists) {
                        $rows[] = [$code, "environment {$name}", 'add'];
                        if ($apply) {
                            CarrierEnvironment::create(['carrier_id' => $carrier->id, 'name' => $name] + $env);
                        }
                    }
                }

                $added = 0;
                foreach (Functions::ALL as $fn => $_) {
                    $exists = $carrier && CarrierFunction::where('carrier_id', $carrier->id)->where('function', $fn)->exists();
                    if ($exists) {
                        continue;
                    }
                    $added++;
                    if ($apply) {
                        $spec = $c['functions'][$fn] ?? null;
                        CarrierFunction::create([
                            'carrier_id' => $carrier->id, 'function' => $fn,
                            'carrier_call' => $spec[0] ?? null,
                            'offered' => $spec !== null && ($spec[0] ?? null) !== null,
                            'enabled' => (bool) ($spec[1] ?? false),
                            'async' => (bool) ($spec[2] ?? false),
                            'changes' => Functions::changes($fn),
                            'notes' => $spec[3] ?? null,
                        ]);
                    }
                }
                if ($added) {
                    $rows[] = [$code, 'functions', "add {$added}"];
                }
            }
        });

        $this->table(['Carrier', 'What', 'Action'], $rows);

        return self::SUCCESS;
    }
}
