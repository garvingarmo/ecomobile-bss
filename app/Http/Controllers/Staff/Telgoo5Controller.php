<?php

namespace App\Http\Controllers\Staff;

use App\Models\Line;
use App\Telgoo5\Bridge;
use App\Telgoo5\Client;
use App\Telgoo5\Unavailable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Staff: compare a Telgoo5-run line with Telgoo5, and take Telgoo5's values (Telgoo5 wins; docs/telgoo5-bridge.md). */
class Telgoo5Controller
{
    public function check(Line $line, Bridge $bridge): RedirectResponse
    {
        if (! $bridge->on()) {
            return back()->withErrors(['line' => 'The Telgoo5 bridge is off (Settings > Integrations > Telgoo5).']);
        }
        try {
            $d = $bridge->lookup((string) $line->msisdn, $line);
        } catch (Unavailable $e) {
            return back()->withErrors(['line' => 'Telgoo5 did not answer: '.$e->getMessage()]);
        }
        if ($d === null) {
            return back()->withErrors(['line' => 'Telgoo5 has no customer with the number '.$line->number().'.']);
        }
        $diff = $line->fresh()->t5_diff;

        return back()->with('ok', $diff ? 'Telgoo5 differs: '.self::describe($diff).'.' : 'The line matches Telgoo5.');
    }

    public function take(Request $request, Line $line, Bridge $bridge): RedirectResponse
    {
        if (! $bridge->on()) {
            return back()->withErrors(['line' => 'The Telgoo5 bridge is off (Settings > Integrations > Telgoo5).']);
        }
        try {
            return back()->with('ok', $bridge->takeTelgoo5($line, $request->user()->name.' <'.$request->user()->email.'>'));
        } catch (Unavailable $e) {
            return back()->withErrors(['line' => 'Telgoo5 did not answer: '.$e->getMessage()]);
        }
    }

    /**
     * Read-only lookup in Telgoo5 by number, SIM or enrollment ID: what the BSS API answers for it (what the dealer portal
     * would get) next to Telgoo5's own fields (PINs, passwords and SSN left out) and the carrier's live status. Nothing changes.
     */
    public function lookup(Request $request, Bridge $bridge): \Illuminate\View\View
    {
        $q = strtoupper(preg_replace('/[\s\-().+]/', '', (string) $request->query('q', '')));
        $out = ['q' => $request->query('q', ''), 'on' => $bridge->on(), 'error' => null, 'api' => null, 'raw' => null, 'live' => null, 'line' => null];
        if ($q === '') {
            return view('staff.telgoo5-lookup', $out);
        }
        $by = match (true) {
            (bool) preg_match('/^\d{18,22}F?$/', $q) => ['sim' => rtrim($q, 'F')],
            Bridge::ten($q) !== '' => ['mdn' => Bridge::ten($q)],
            (bool) preg_match('/^[A-Z]{1,6}\d{3,12}$/', $q) => ['enrollment_id' => $q],
            default => null,
        };
        if ($by === null) {
            return view('staff.telgoo5-lookup', ['error' => 'Enter a 10-digit number, a SIM number or an enrollment ID.'] + $out);
        }
        if (! $bridge->on()) {
            return view('staff.telgoo5-lookup', ['error' => 'The Telgoo5 bridge is off (Settings > Integrations > Telgoo5).'] + $out);
        }
        try {
            $d = $bridge->info($by);
        } catch (Unavailable $e) {
            return view('staff.telgoo5-lookup', ['error' => 'Telgoo5 did not answer: '.$e->getMessage()] + $out);
        }
        if ($d === null) {
            return view('staff.telgoo5-lookup', ['error' => 'Telgoo5 has no customer for '.$q.'.'] + $out);
        }
        $line = \App\Models\Line::where('msisdn', Bridge::ten((string) ($d['mdn'] ?? '')))->latest('id')->first();
        if ($line !== null) {
            $bridge->compare($line, $d);
        }
        $api = $bridge->view($d, $line);
        $api['plan_name'] = \App\Api\Neutral::text($api['plan_name']);
        $raw = [];
        foreach ($d as $k => $v) {
            if (! preg_match('/password|pin$|^pin|ssn|dob|security/i', (string) $k)) {
                $raw[$k] = is_array($v) ? json_encode($v, JSON_UNESCAPED_SLASHES) : (string) $v;
            }
        }
        ksort($raw);
        $raw = array_map(fn ($v) => preg_replace('/LPA:1\$[^"\s]+/', 'LPA:1$… (eSIM code hidden)', $v), $raw);

        $request->session()->put('t5_topup_ref', $ref = 'staff-'.\Illuminate\Support\Str::uuid());   // one form, one top-up

        return view('staff.telgoo5-lookup', ['ref' => $ref, 'api' => $api, 'raw' => $raw, 'live' => $bridge->live(strtoupper((string) $d['enrollment_id'])), 'line' => $line?->fresh()] + $out);
    }

    /**
     * Staff top-up of a Telgoo5-run line (cash, already paid): the same rules as the API (Dispatched, Active or Suspend
     * only; a family member's renewal to the main line). Authenticator code and reason; one top-up per form shown.
     */
    public function topUp(Request $request, Bridge $bridge, \App\Staff\TwoFactor $twoFactor): RedirectResponse
    {
        $data = $request->validate(['number' => ['required', 'regex:/^\d{10}$/'], 'amount' => ['required', 'numeric', 'min:1', 'max:200'],
            'ref' => ['required', 'string', 'max:64'], 'code' => ['required', 'string'], 'reason' => ['required', 'string', 'min:3', 'max:200']]);
        $back = redirect()->route('staff.telgoo5.lookup', ['q' => $data['number']]);
        if ($request->session()->get('t5_topup_ref') !== $data['ref']) {
            return $back->withErrors(['line' => 'This form was already used (or is old). Look the number up again before another top-up.']);
        }
        if (! $twoFactor->check($request->user(), (string) $data['code'])) {
            return $back->withErrors(['code' => $twoFactor->whyRefused($request->user(), (string) $data['code'])]);
        }
        if (! $bridge->on()) {
            return $back->withErrors(['line' => 'The Telgoo5 bridge is off (Settings > Integrations > Telgoo5).']);
        }
        $request->session()->forget('t5_topup_ref');
        $by = $request->user()->name.' <'.$request->user()->email.'>';
        $cents = (int) round((float) $data['amount'] * 100);
        $line = \App\Models\Line::where('msisdn', $data['number'])->latest('id')->first();
        try {
            $r = $bridge->topUp($data['number'], $cents, $data['ref'], $by.' ('.$data['reason'].')', $line);
        } catch (Unavailable $e) {
            return $back->withErrors(['line' => 'Telgoo5 did not answer; nothing was sent: '.$e->getMessage()]);
        }
        \Illuminate\Support\Facades\Log::warning('Telgoo5 top-up by staff', ['number' => '…'.substr($data['number'], -4), 'cents' => $cents, 'ok' => $r['ok'], 'by' => $request->user()->email, 'reason' => $data['reason']]);

        return $r['ok'] ? $back->with('ok', $r['message']) : $back->withErrors(['line' => $r['message']]);
    }

    /**
     * Plans: the BSS (the one place for plans) against Telgoo5's plan_list for a state (read-only; Telgoo5 changes only when
     * the owner instructs Telgoo5). Flags a plan with no Telgoo5 code, a code Telgoo5 does not offer in the state, a price
     * or name that differs.
     */
    public function plans(Request $request, Client $t5): \Illuminate\View\View
    {
        $state = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) $request->query('state', 'FL'))) ?: 'FL';
        $zip = \App\Models\ServiceZip::where('state', $state)->where('active', true)->orderBy('zip')->value('zip');
        $out = ['state' => $state, 'zip' => $zip, 'error' => null, 'rows' => []];
        if (! $t5->enabled()) {
            return view('staff.plans.telgoo5', ['error' => 'The Telgoo5 bridge is off (Settings > Integrations > Telgoo5).'] + $out);
        }
        if ($zip === null) {
            return view('staff.plans.telgoo5', ['error' => 'No active service ZIP in '.$state.' to ask Telgoo5 with.'] + $out);
        }
        $r = $t5->call('/plan', ['action' => 'plan_list', 'zip_code' => $zip, 'enrollment_type' => 'NON_LIFELINE', 'is_family_plan' => 'N', 'plan_id' => '',
            'external_transaction_id' => Bridge::txId('PC')], 40);
        if (! $r->ok()) {
            return view('staff.plans.telgoo5', ['error' => 'Telgoo5 did not return its plans: '.$r->message()] + $out);
        }
        $t = collect((array) ($r->get('data') ?? []))->map(fn ($p) => (array) $p)->groupBy(fn ($p) => trim((string) ($p['plan_code'] ?? '')));
        $pricing = app(\App\Plans\PlanPricing::class);
        foreach (\App\Models\Plan::whereIn('status', ['active', 'hidden'])->orderBy('display_order')->orderBy('code')->get() as $plan) {
            $code = trim((string) $plan->t5_plan_code);
            $theirs = $code !== '' ? $t->get($code, collect())->first(fn ($p) => in_array(strtoupper((string) ($p['plan_state'] ?? '')), ['', $state], true)) : null;
            $bssPrice = $pricing->current($plan, $state)['price'] ?? null;
            $t5Price = is_numeric($theirs['total_plan_price'] ?? null) ? (int) round((float) $theirs['total_plan_price'] * 100) : null;
            $flags = array_values(array_filter([
                $code === '' ? 'no Telgoo5 code' : null,
                $code !== '' && $theirs === null ? 'Telgoo5 does not offer code '.$code.' in '.$state : null,
                $theirs && $bssPrice !== null && $t5Price !== null && $t5Price !== $bssPrice ? 'price differs' : null,
                $theirs && ! self::sameAllowance((string) $plan->name, (string) ($theirs['plan_name'] ?? '')) ? 'data in the names differs' : null,
            ]));
            $out['rows'][] = ['plan' => $plan, 'code' => $code, 't5' => $theirs, 'bss_price' => $bssPrice, 't5_price' => $t5Price, 'flags' => $flags];
        }

        return view('staff.plans.telgoo5', $out);
    }

    /** "5GB" in both names (or neither names an amount): the check that found the 7 mismatches (portal, Dec 8 2026). */
    public static function sameAllowance(string $a, string $b): bool
    {
        $gb = fn (string $s) => preg_match('/(\d+(?:\.\d+)?)\s*GB/i', $s, $m) ? (float) $m[1] : null;

        return $gb($a) === $gb($b);
    }

    /** "status: active (BSS) / suspended (Telgoo5), …" */
    public static function describe(array $diff): string
    {
        $names = ['status' => 'status', 'paid_through' => 'paid through', 'iccid' => 'SIM', 'imei' => 'IMEI'];

        return implode('; ', array_map(fn ($k, $v) => ($names[$k] ?? $k).': '.($v[0] ?? '–').' in the BSS, '.($v[1] ?? '–').' in Telgoo5', array_keys($diff), $diff));
    }
}
