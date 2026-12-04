<?php

namespace App\Console\Commands;

use App\Carriers\PlanFormats\PlanFormats;
use App\Models\Carrier;
use App\Models\CarrierPlan;
use App\Models\CarrierPlanCost;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Loads a carrier's plans from a JSON file in the carrier's own plan format (e.g. database/data/pwg-plans.json,
 * copied from the carrier's portal). Dry run unless --apply. A plan already in the BSS is updated, never duplicated;
 * its status is kept unless the file gives one. A cost is added only when it differs from the current cost.
 */
class CarrierPlansLoad extends Command
{
    protected $signature = 'carrier-plans:load {carrier} {file} {--apply : save; without it nothing is changed}';

    protected $description = 'Load a carrier\'s plans from a file in its own plan format (dry run unless --apply)';

    public function handle(): int
    {
        $carrier = Carrier::where('code', $this->argument('carrier'))->first();
        if ($carrier === null || ($format = PlanFormats::for($carrier)) === null) {
            $this->error('Unknown carrier, or the carrier has no plan format.');

            return self::FAILURE;
        }
        $json = json_decode((string) @file_get_contents($this->argument('file')), true);
        if (! is_array($json['plans'] ?? null)) {
            $this->error('The file is not a plan file (needs "plans": [...]).');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $this->line($apply ? 'Saving.' : 'DRY RUN: nothing is changed. Add --apply to save.');
        $rows = [];
        $todo = [];
        $bad = 0;
        foreach ($json['plans'] as $i => $p) {
            $in = (array) ($p['values'] ?? []);
            $v = Validator::make(['v' => $in, 'status' => $p['status'] ?? null, 'monthly_cost' => $p['monthly_cost'] ?? null],
                array_merge(PlanFormats::rules($format, $carrier), [
                    'status' => ['nullable', Rule::in(CarrierPlan::STATUSES)],
                    'monthly_cost' => ['nullable', 'numeric', 'min:0', 'max:100000'],
                ]));
            if ($v->fails()) {
                $bad++;
                $this->error('Plan #'.($i + 1).' ('.($in[$format->codeField()] ?? '?').'): '.implode(' ', $v->errors()->all()));

                continue;
            }
            $values = PlanFormats::values($format, $in);
            $std = $format->standard($values);
            $plan = CarrierPlan::where('carrier_id', $carrier->id)->where('code', $std['code'])->first();
            $cost = isset($p['monthly_cost']) ? (int) round($p['monthly_cost'] * 100) : null;

            $what = $plan === null ? 'new' : ((($plan->raw['values'] ?? null) == $values && ($p['status'] ?? $plan->status) === $plan->status) ? 'unchanged' : 'updated');
            $costNow = $plan?->costOn();
            $costNote = $cost === null ? '' : ($costNow === $cost ? '' : ' cost $'.number_format($cost / 100, 2).($costNow !== null ? ' (was $'.number_format($costNow / 100, 2).')' : ''));
            $rows[] = [$std['code'], $std['name'], $what.$costNote, number_format($std['data_mb']).' MB', $std['high_speed_mb'] !== null ? number_format($std['high_speed_mb']).' MB' : '-', $std['validity_days']];

            if ($what !== 'unchanged' || $costNote !== '') {
                $todo[] = function () use ($plan, $carrier, $format, $values, $std, $p, $cost, $costNow) {
                    $plan ??= new CarrierPlan(['carrier_id' => $carrier->id, 'status' => 'unconfirmed', 'esim_allowed' => true, 'byod_allowed' => true]);
                    $plan->fill($std + ['raw' => ['format' => $format->id(), 'values' => $values],
                        'billing_code_id' => PlanFormats::billingCodeId($format, $carrier, $values)]);
                    if (! empty($p['status'])) {
                        $plan->status = $p['status'];
                    }
                    $plan->save();
                    if ($cost !== null && $cost !== $costNow) {
                        $today = now()->toDateString();
                        CarrierPlanCost::where('carrier_plan_id', $plan->id)->whereNull('effective_to')->where('effective_from', '<', $today)
                            ->update(['effective_to' => now()->subDay()->toDateString()]);
                        CarrierPlanCost::create(['carrier_plan_id' => $plan->id, 'monthly_cents' => $cost, 'effective_from' => $today,
                            'set_by' => 'carrier-plans:load', 'note' => $p['cost_note'] ?? null]);
                    }
                };
            }
        }

        // Nothing is saved unless every plan in the file is valid.
        if ($apply && $bad === 0) {
            DB::transaction(function () use ($todo) {
                foreach ($todo as $save) {
                    $save();
                }
            });
        } elseif ($apply) {
            $this->error('Nothing saved: fix the refused plan(s) first.');
        }

        $this->table(['Code', 'Name', 'Change', 'Data', 'High speed', 'Days'], $rows);
        $this->line(count($rows).' plan(s) read'.($bad ? ", {$bad} refused (see above)" : '').'.');

        return $bad ? self::FAILURE : self::SUCCESS;
    }
}
