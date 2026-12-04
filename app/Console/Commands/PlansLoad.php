<?php

namespace App\Console\Commands;

use App\Models\Carrier;
use App\Models\CarrierPlan;
use App\Models\Plan;
use App\Plans\PlanForm;
use App\Plans\PlanPricing;
use App\Plans\PlanService;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Loads EcoMobile plans from a JSON file (database/data/ecomobile-plans.json): details, price, carrier mappings, status.
 * Dry run unless --apply; nothing is saved unless every plan in the file is valid. Every change goes through
 * PlanService, so it is recorded in the plan's history like a change made on the Plans page.
 */
class PlansLoad extends Command
{
    protected $signature = 'plans:load {file} {--apply : save; without it nothing is changed}';

    protected $description = 'Load EcoMobile plans from a file (dry run unless --apply)';

    public function handle(PlanService $svc, PlanPricing $pricing): int
    {
        $json = json_decode((string) @file_get_contents($this->argument('file')), true);
        if (! is_array($json['plans'] ?? null)) {
            $this->error('The file is not a plan file (needs "plans": [...]).');

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');
        $this->line($apply ? 'Saving.' : 'DRY RUN: nothing is changed. Add --apply to save.');
        $by = 'plans:load';
        $reason = 'from '.basename($this->argument('file'));

        $todo = [];
        $bad = 0;
        foreach ($json['plans'] as $i => $p) {
            $in = (array) ($p['details'] ?? []);
            $code = strtoupper((string) ($in['code'] ?? '?'));
            $existing = Plan::where('code', $code)->first();
            $rules = PlanForm::rules($existing);
            unset($rules['reason']);
            if ($existing) {
                unset($in['code']);
            }
            $v = Validator::make($in, $rules);
            $price = (array) ($p['price'] ?? []);
            $errors = $v->fails() ? $v->errors()->all() : [];
            if (! is_numeric($price['price'] ?? null)) {
                $errors[] = 'price.price is needed.';
            }
            if (! in_array($p['status'] ?? 'draft', Plan::STATUSES, true)) {
                $errors[] = 'status must be one of '.implode(', ', Plan::STATUSES).'.';
            }
            $maps = [];
            foreach ((array) ($p['mappings'] ?? []) as $m) {
                $carrier = Carrier::where('code', $m['carrier'] ?? '')->first();
                $cp = $carrier ? CarrierPlan::where('carrier_id', $carrier->id)->where('code', (string) ($m['carrier_plan'] ?? ''))->first() : null;
                if ($cp === null) {
                    $errors[] = 'Unknown carrier plan '.($m['carrier'] ?? '?').' '.($m['carrier_plan'] ?? '?').' (load the carrier\'s plans first).';
                } else {
                    $maps[] = [$cp, ! empty($m['esim_route'])];
                }
            }
            if ($errors) {
                $bad++;
                $this->error('Plan #'.($i + 1)." ({$code}): ".implode(' ', $errors));

                continue;
            }

            $data = PlanForm::data(Request::create('/', 'POST', $in));
            $cents = ['price' => PlanForm::cents($price['price']), 'activation_fee' => PlanForm::cents($price['activation_fee'] ?? 0),
                'sim_fee' => PlanForm::cents($price['sim_fee'] ?? 0)];
            $now = $existing ? $pricing->current($existing) : null;
            $priceChange = $now === null || $now['price'] !== $cents['price'] || $now['activation_fee'] !== $cents['activation_fee'] || $now['sim_fee'] !== $cents['sim_fee'];
            $mapText = implode(', ', array_map(fn ($m) => $m[0]->carrier->code.' '.$m[0]->code.($m[0]->billingCode ? ' ('.$m[0]->billingCode->code.')' : '').($m[1] ? ' eSIM route' : ''), $maps));

            $this->table(['', $code.($existing ? ' (exists: updated)' : ' (new)')], [
                ['Name', $data['name']], ['Internal name', $data['internal_name']],
                ['Talk / text', ($data['unlimited_talk'] ? 'unlimited' : ($data['talk_minutes'] ?? '-')).' / '.($data['unlimited_text'] ? 'unlimited' : ($data['texts'] ?? '-'))],
                ['Data', number_format((int) $data['data_mb']).' MB, '.number_format((int) $data['high_speed_mb']).' MB high speed, then '.($data['after_high_speed'] ?? '-')],
                ['Hotspot', $data['hotspot_mb'] === null ? 'not limited' : ($data['hotspot_mb'] === 0 ? 'none' : number_format($data['hotspot_mb']).' MB')],
                ['Cycle', $data['cycle_days'].' '.$data['cycle_type']],
                ['States', $data['states'] ? implode(', ', $data['states']) : 'all'],
                ['Sold in', implode(', ', $data['channels'])],
                ['SIM', ($data['esim_allowed'] ? 'eSIM' : '').($data['esim_allowed'] && $data['physical_allowed'] ? ' and ' : '').($data['physical_allowed'] ? 'physical' : '')],
                ['Price', '$'.number_format($cents['price'] / 100, 2).', activation fee $'.number_format($cents['activation_fee'] / 100, 2).', SIM $'.number_format($cents['sim_fee'] / 100, 2).($priceChange ? '' : ' (unchanged)')],
                ['Carrier', $mapText],
                ['Status', $p['status'] ?? 'draft'],
            ]);

            $todo[] = function () use ($svc, $existing, $data, $cents, $priceChange, $maps, $p, $by, $reason) {
                $plan = $existing ?? $svc->create($data, $by, $reason);
                if ($existing) {
                    $svc->update($plan, $data, $by, $reason);
                }
                if ($priceChange) {
                    $svc->setPrice($plan, $cents, null, 'next_renewal', $by, $reason);
                }
                foreach ($maps as [$cp, $esim]) {
                    $current = $plan->activeMappings()->first(fn ($m) => $m->carrier_plan_id === $cp->id);
                    if ($current === null || (bool) $current->esim_route !== $esim) {
                        $svc->addMapping($plan, $cp, ['esim_route' => $esim], $by, $reason);
                    }
                }
                $status = $p['status'] ?? 'draft';
                if ($plan->fresh()->status !== $status) {
                    $svc->setStatus($plan->fresh(), $status, $by, $reason);
                }
            };
        }

        if ($bad) {
            $this->error('Nothing saved: fix the refused plan(s) first.');

            return self::FAILURE;
        }
        if ($apply) {
            DB::transaction(function () use ($todo) {
                foreach ($todo as $save) {
                    $save();
                }
            });
            $this->info('Saved.');
        }

        return self::SUCCESS;
    }
}
