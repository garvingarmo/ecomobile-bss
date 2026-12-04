<?php

namespace App\Http\Controllers\Staff;

use App\Models\TaxRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Fallback tax rules: used only when the tax service cannot answer (owner, Dec 4 2026). Changes: admin. */
class TaxRuleController
{
    public function index(): View
    {
        return view('staff.tax-rules', ['rules' => TaxRule::orderByDesc('active')->orderBy('level')->orderBy('name')->get()]);
    }

    public function save(Request $request, ?TaxRule $rule = null): RedirectResponse
    {
        $d = $request->validate([
            'name' => ['required', 'string', 'max:100'], 'level' => ['required', 'in:federal,state,local'],
            'states' => ['nullable', 'string', 'max:400'], 'kind' => ['required', 'in:rate,amount'],
            'value' => ['required', 'numeric', 'min:0', 'max:100000'], 'charged_on' => ['required', 'in:plan_price,activation_fee,all'],
            'effective_from' => ['nullable', 'date'], 'reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);
        $states = array_values(array_filter(array_map(fn ($s) => strtoupper(trim($s)), explode(',', (string) ($d['states'] ?? '')))));
        foreach ($states as $s) {
            if (! preg_match('/^[A-Z]{2}$/', $s)) {
                throw ValidationException::withMessages(['states' => "\"{$s}\" is not a state code."]);
            }
        }
        if ($d['kind'] === 'rate' && $d['value'] > 100) {
            throw ValidationException::withMessages(['value' => 'A rate is at most 100 %.']);
        }

        $rule ??= new TaxRule;
        $rule->fill([
            'name' => $d['name'], 'level' => $d['level'], 'states' => $states ?: null,
            'rate_ppm' => $d['kind'] === 'rate' ? (int) round($d['value'] * 10000) : null,
            'amount_cents' => $d['kind'] === 'amount' ? (int) round($d['value'] * 100) : null,
            'charged_on' => $d['charged_on'], 'effective_from' => $d['effective_from'] ?? ($rule->effective_from ?? now()),
            'active' => true,
        ])->save();
        Log::warning('Tax rule saved', ['rule' => $rule->id, 'name' => $rule->name, 'by' => $request->user()->email, 'reason' => $d['reason']]);

        return back()->with('ok', "Tax rule \"{$rule->name}\" saved.");
    }

    public function toggle(Request $request, TaxRule $rule): RedirectResponse
    {
        $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']]);
        $rule->update(['active' => ! $rule->active]);
        Log::warning('Tax rule switched', ['rule' => $rule->id, 'active' => $rule->active, 'by' => $request->user()->email, 'reason' => $request->input('reason')]);

        return back()->with('ok', "\"{$rule->name}\" switched ".($rule->active ? 'on' : 'off').'.');
    }
}
