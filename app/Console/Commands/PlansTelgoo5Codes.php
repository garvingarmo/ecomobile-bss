<?php

namespace App\Console\Commands;

use App\Models\Plan;
use App\Models\SettingChange;
use Illuminate\Console\Command;

/**
 * Fills each BSS plan's Telgoo5 plan code from database/data/telgoo5-plan-codes.json, matched by the plan's Dealer portal
 * plan ID. Dry run unless --apply. A plan that already has another code is left as it is (and shown).
 */
class PlansTelgoo5Codes extends Command
{
    protected $signature = 'plans:telgoo5-codes {file=database/data/telgoo5-plan-codes.json} {--apply : save (otherwise a dry run)}';

    protected $description = 'Set BSS plans\' Telgoo5 plan codes from the dealer portal\'s list (dry run unless --apply)';

    public function handle(): int
    {
        $path = base_path((string) $this->argument('file'));
        $data = json_decode((string) @file_get_contents($path), true);
        if (! is_array($data['codes'] ?? null)) {
            $this->error('Not a plan code list: '.$path);

            return self::FAILURE;
        }
        $codes = $data['codes'];
        $held = (array) ($data['held'] ?? []);
        $apply = (bool) $this->option('apply');
        $this->line($apply ? 'APPLY: saving.' : 'DRY RUN: nothing is saved (add --apply to save).');
        $rows = [];
        $set = 0;
        foreach (Plan::orderBy('display_order')->orderBy('code')->get() as $plan) {
            $pid = (string) $plan->portal_plan_id;
            $row = [$plan->code, $plan->name, $plan->status, $pid !== '' ? $pid : '-', (string) ($plan->t5_plan_code ?? '-')];
            $new = $pid !== '' ? ($codes[$pid]['code'] ?? null) : null;
            $what = match (true) {
                $pid === '' => 'no portal plan ID on this plan: enter it on the Plans page',
                isset($held[$pid]) => 'held (owner reviewing): '.$held[$pid],
                $new === null => 'portal plan ID not in the list',
                (string) $plan->t5_plan_code === $new => 'already '.$new,
                $plan->t5_plan_code !== null && $plan->t5_plan_code !== '' => 'has another code ('.$plan->t5_plan_code.'): left as it is',
                default => 'set to '.$new.' ('.$codes[$pid]['name'].', $'.$codes[$pid]['price'].')',
            };
            if (str_starts_with($what, 'set to ')) {
                $set++;
                if ($apply) {
                    $plan->update(['t5_plan_code' => $new]);
                    SettingChange::create(['key' => "plan.{$plan->code}.t5_plan_code", 'old_value' => '', 'new_value' => $new,
                        'by' => 'plans:telgoo5-codes', 'reason' => 'Telgoo5 plan code from the dealer portal (portal plan '.$pid.')']);
                }
            }
            $rows[] = array_merge($row, [$what]);
        }
        $this->table(['BSS plan', 'Name', 'Status', 'Portal plan ID', 'Telgoo5 code now', 'Result'], $rows);
        $used = Plan::whereNotNull('portal_plan_id')->pluck('portal_plan_id')->map(fn ($v) => (string) $v)->all();
        $missing = array_diff(array_keys($codes), $used);
        if ($missing) {
            $this->line('Portal plans with no BSS plan yet: '.implode(', ', array_map(fn ($id) => $id.' ('.$codes[$id]['name'].')', $missing)));
        }
        $this->line(($apply ? 'Saved: ' : 'Would set: ').$set.' plan(s).');

        return self::SUCCESS;
    }
}
