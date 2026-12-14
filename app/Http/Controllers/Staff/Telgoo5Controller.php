<?php

namespace App\Http\Controllers\Staff;

use App\Models\Line;
use App\Telgoo5\Bridge;
use App\Telgoo5\Client;
use App\Telgoo5\Unavailable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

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
        $out = ['q' => $request->query('q', ''), 'on' => $bridge->on(), 'error' => null, 'api' => null, 'raw' => null, 'live' => null, 'line' => null, 'ild' => null, 'usage' => null];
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

        // NetworkIP (international calling): Telgoo5's API does not return the NETIP account ID; NetworkIP does, by number (read-only)
        $nip = app(\App\Ild\NetworkIp::class);
        $ild = $nip->configured() && strlen((string) $api['number']) === 10 ? $nip->lookup((string) $api['number']) : null;

        $usage = $bridge->usage(strtoupper((string) $d['enrollment_id']), self::day($d['plan_start_date'] ?? null));

        return view('staff.telgoo5-lookup', ['usage' => $usage, 'ild' => $ild, 'ref' => $ref, 'api' => $api, 'raw' => $raw, 'live' => $bridge->live(strtoupper((string) $d['enrollment_id'])), 'line' => $line?->fresh()] + $out);
    }

    /**
     * Staff top-up of a Telgoo5-run line (cash, already paid): the same rules as the API (Dispatched, Active or Suspend
     * only; a family member's renewal to the main line). Authenticator code and reason; one top-up per form shown.
     */
    public function topUp(Request $request, Bridge $bridge, \App\Staff\TwoFactor $twoFactor): RedirectResponse
    {
        $data = $request->validate(['number' => ['required', 'regex:/^\d{10}$/'], 'amount' => ['required', 'numeric', 'min:1', 'max:200'],
            'ref' => ['required', 'string', 'max:64'], 'code' => [$twoFactor->actionCodeNeeded($request->user()) ? 'required' : 'nullable', 'string'], 'reason' => ['required', 'string', 'min:3', 'max:200']]);
        $back = $this->backTo($data['number']);
        if ($request->session()->get('t5_topup_ref') !== $data['ref']) {
            return $back->withErrors(['line' => 'This form was already used (or is old). Look the number up again before another top-up.']);
        }
        if (! $twoFactor->confirmAction($request->user(), $data['code'] ?? null)) {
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

    /** Line changes through Telgoo5 (admin, reason): Wi-Fi Calling on / off, new number, new SIM, new eSIM. */
    public function lineChange(Request $request, Bridge $bridge, \App\Staff\TwoFactor $twoFactor): RedirectResponse
    {
        // SIM and eSIM swaps are not here: they need a second person (LineRequestController)
        $d = $request->validate(['number' => ['required', 'regex:/^\d{10}$/'], 'change' => ['required', 'in:wifi_on,wifi_off,number,device,vm_reset,network_reset,cancel'],
            'zip' => ['nullable', 'digits:5'], 'imei' => ['nullable', 'required_if:change,device', 'string', 'max:20'],
            'device_reason' => ['nullable', 'in:'.implode(',', array_keys(Bridge::DEVICE_REASONS))], 'code' => $twoFactor->actionCodeNeeded($request->user()) ? ['nullable', 'required_if:change,cancel', 'string'] : ['nullable', 'string'],
            'reason' => ['required', 'string', 'min:3', 'max:200']], ['imei.required_if' => 'Enter the new phone\'s IMEI.', 'code.required_if' => 'Enter your authenticator code to cancel a line.']);
        if ($d['change'] === 'cancel' && ! $twoFactor->confirmAction($request->user(), $d['code'] ?? null)) {
            return back()->withErrors(['code' => $twoFactor->whyRefused($request->user(), (string) $d['code'])]);
        }
        $by = $request->user()->name.' <'.$request->user()->email.'> ('.$d['reason'].')';
        $line = \App\Models\Line::where('msisdn', $d['number'])->latest('id')->first();
        try {
            $r = match ($d['change']) {
                'wifi_on', 'wifi_off' => $bridge->wifiCalling($d['number'], $d['change'] === 'wifi_on', $by, $line),
                'number' => $bridge->changeNumber($d['number'], (string) ($d['zip'] ?? ''), $by, $line),
                'device' => $bridge->deviceSwap($d['number'], (string) $d['imei'], (string) ($d['device_reason'] ?? 'upgrade'), $by, $line),
                'vm_reset', 'network_reset' => $bridge->feature($d['number'], $d['change'], $by, $line),
                'cancel' => $bridge->cancelLine($d['number'], $by, $line),
            };
        } catch (Unavailable $e) {
            return back()->withErrors(['line' => 'Telgoo5 did not answer; nothing was sent: '.$e->getMessage()]);
        }
        \Illuminate\Support\Facades\Log::info('Telgoo5 line change by staff', ['change' => $d['change'], 'number' => '…'.substr($d['number'], -4), 'ok' => $r['ok'], 'by' => $request->user()->email]);
        $q = $d['change'] === 'number' && ! empty($r['new']) ? $r['new'] : $d['number'];

        return $r['ok'] ? $this->backTo($q)->with('ok', $r['message']) : back()->withErrors(['line' => $r['message']]);
    }

    /** Renew the plan, or change it, through Telgoo5, paid from the customer's Telgoo5 wallet (admin, reason). */
    public function plan(Request $request, Bridge $bridge): RedirectResponse
    {
        $d = $request->validate(['number' => ['required', 'regex:/^\d{10}$/'], 'plan' => ['required', 'integer'], 'renew' => ['required', 'in:0,1'],
            'reason' => ['required', 'string', 'min:3', 'max:200']]);
        $plan = \App\Models\Plan::where('kind', 'plan')->whereIn('status', ['active', 'hidden'])->whereNotNull('t5_plan_code')->findOrFail($d['plan']);
        $line = \App\Models\Line::where('msisdn', $d['number'])->latest('id')->first();
        try {
            $r = $bridge->changePlan($d['number'], $plan, $d['renew'] === '1', $request->user()->name.' <'.$request->user()->email.'> ('.$d['reason'].')', $line);
        } catch (Unavailable $e) {
            return back()->withErrors(['line' => 'Telgoo5 did not answer; nothing was sent: '.$e->getMessage()]);
        }

        return $r['ok'] ? $this->backTo($d['number'])->with('ok', $r['message']) : back()->withErrors(['line' => $r['message']]);
    }

    /** Port a number from another carrier onto a line run by Telgoo5 (an existing subscriber); recorded as the line's port-in. */
    public function portIn(Request $request, Bridge $bridge): RedirectResponse
    {
        $request->merge(['port_number' => preg_replace('/\D/', '', (string) $request->input('port_number')), 'zip' => preg_replace('/\D/', '', (string) $request->input('zip'))]);
        $d = $request->validate(['line' => ['required', 'integer', 'exists:lines,id'], 'port_number' => ['required', 'regex:/^\d{10}$/'],
            'current_carrier' => ['required', 'string', 'max:40'], 'account' => ['required', 'string', 'max:40'], 'pin' => ['required', 'string', 'max:20'],
            'first_name' => ['required', 'string', 'max:60'], 'last_name' => ['required', 'string', 'max:60'], 'address1' => ['required', 'string', 'max:100'],
            'address2' => ['nullable', 'string', 'max:100'], 'city' => ['required', 'string', 'max:60'], 'state' => ['required', 'string', 'size:2'],
            'zip' => ['required', 'regex:/^\d{5}$/'], 'reason' => ['required', 'string', 'min:3', 'max:200']],
            ['port_number.regex' => 'Enter the 10-digit number to bring in.', 'zip.regex' => 'Enter the 5-digit ZIP on the old account.']);
        $line = \App\Models\Line::findOrFail($d['line']);
        if (! $line->byTelgoo5() || ! $line->msisdn) {
            return back()->withErrors(['line' => 'Port-in onto a line the BSS runs comes with the carrier connection.']);
        }
        if (\App\Models\PortIn::where('line_id', $line->id)->whereIn('status', \App\Models\PortIn::OPEN)->exists()) {
            return back()->withErrors(['line' => 'A port-in is already open on this line: check or cancel it first.']);
        }
        $by = $request->user()->name.' <'.$request->user()->email.'>';
        try {
            $r = $bridge->portInExisting((string) $line->msisdn, ['number' => $d['port_number']] + $d, $by.' ('.$d['reason'].')', $line);
        } catch (Unavailable $e) {
            return back()->withErrors(['line' => 'Telgoo5 did not answer; nothing was sent: '.$e->getMessage()]);
        }
        if (! $r['ok']) {
            return back()->withErrors(['line' => $r['message']]);
        }
        \App\Models\PortIn::create(['line_id' => $line->id, 'carrier_id' => $line->carrier_id, 'msisdn' => $d['port_number'], 'status' => 'pending',
            'carrier_status' => 'Sent through Telgoo5', 'old_account' => $d['account'], 'old_pin' => $d['pin'], 'first_name' => $d['first_name'], 'last_name' => $d['last_name'],
            'billing' => ['street1' => $d['address1'], 'street2' => $d['address2'] ?? null, 'city' => $d['city'], 'state' => strtoupper($d['state']), 'zip' => $d['zip'],
                'from' => $d['current_carrier']], 'authorized_by' => mb_substr($by, 0, 120), 'pay_on_completion' => false, 'created_by' => mb_substr($by, 0, 150)]);

        return $this->backTo((string) $line->msisdn)->with('ok', $r['message']);
    }

    /** The port-in's status now (query_portin); finished ports close here. */
    public function portInCheck(Request $request, \App\Models\PortIn $port, Bridge $bridge): RedirectResponse
    {
        $line = $port->line;
        $back = redirect()->route('staff.customers.show', ['customer' => $line->customer_id, 'tab' => 'lines', 'line' => $line->id]);
        try {
            $text = $line->msisdn ? $bridge->portStatusOnto((string) $line->msisdn, (string) $port->msisdn) : null;
        } catch (Unavailable $e) {
            return $back->withErrors(['line' => 'Telgoo5 did not answer: '.$e->getMessage()]);
        }
        $t = strtolower((string) $text);
        $status = match (true) {
            $text === null => $line->msisdn === $port->msisdn ? 'completed' : $port->status,
            str_contains($t, 'complete') || str_contains($t, 'activated') => 'completed',
            str_contains($t, 'cancel') => 'cancelled',
            str_contains($t, 'resolution') || str_contains($t, 'reject') || str_contains($t, 'conflict') => 'resolution_required',
            str_contains($t, 'confirm') => 'confirmed',
            str_contains($t, 'delay') => 'delayed',
            default => 'pending',
        };
        $port->update(['status' => $status, 'carrier_status' => mb_substr($text ?? 'No port found at the carrier', 0, 191), 'checks' => $port->checks + 1, 'last_checked_at' => now()]
            + ($status === 'completed' ? ['completed_at' => now(), 'old_account' => null, 'old_pin' => null] : [])
            + ($status === 'cancelled' ? ['cancelled_at' => now(), 'old_account' => null, 'old_pin' => null] : []));

        return $back->with('ok', 'Port-in of '.$port->msisdn.': '.($text ?? 'no port found at the carrier').'.');
    }

    public function portInCancel(Request $request, \App\Models\PortIn $port, Bridge $bridge): RedirectResponse
    {
        $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']]);
        $line = $port->line;
        $back = redirect()->route('staff.customers.show', ['customer' => $line->customer_id, 'tab' => 'lines', 'line' => $line->id]);
        try {
            $r = $bridge->portCancelOnto((string) $line->msisdn, (string) $port->msisdn);
        } catch (Unavailable $e) {
            return $back->withErrors(['line' => 'Telgoo5 did not answer: '.$e->getMessage()]);
        }
        if (! $r['ok']) {
            return $back->withErrors(['line' => $r['message']]);
        }
        $port->update(['status' => 'cancelled', 'cancelled_at' => now(), 'old_account' => null, 'old_pin' => null, 'carrier_status' => 'Cancelled by staff']);
        $line->events()->create(['event' => 'port_cancelled', 'summary' => 'Port-in of '.$port->msisdn.' cancelled ('.$request->input('reason').')',
            'by' => $request->user()->name.' <'.$request->user()->email.'>']);

        return $back->with('ok', $r['message']);
    }

    /** After an action: the customer's profile on that line (every Telgoo5 customer has its BSS copy), else the Telgoo5 view. */
    private function backTo(string $number): RedirectResponse
    {
        $line = \App\Models\Line::where('msisdn', $number)->latest('id')->first();

        return $line ? redirect()->route('staff.customers.show', ['customer' => $line->customer_id, 'tab' => 'lines', 'line' => $line->id])
            : redirect()->route('staff.telgoo5.lookup', ['q' => $number]);
    }

    private static function day(mixed $v): ?string
    {
        $v = substr(trim((string) $v), 0, 10);

        return preg_match('/^\d{4}-\d\d-\d\d$/', $v) ? $v : null;
    }

    /** Give a top-up (data, international calling) to a line run by Telgoo5: paid (money taken) or free (payment skipped). */
    public function giveTopup(Request $request, Bridge $bridge, \App\Staff\TwoFactor $twoFactor): RedirectResponse
    {
        $data = $request->validate(['number' => ['required', 'regex:/^\d{10}$/'], 'addon' => ['required', 'string', 'max:40'], 'free' => ['required', 'in:0,1'],
            'ref' => ['required', 'string', 'max:64'], 'code' => [$twoFactor->actionCodeNeeded($request->user()) ? 'required' : 'nullable', 'string'], 'reason' => ['required', 'string', 'min:3', 'max:200']]);
        $back = $this->backTo($data['number']);
        if ($request->session()->get('t5_topup_ref') !== $data['ref']) {
            return $back->withErrors(['line' => 'This form was already used (or is old). Look the number up again.']);
        }
        if (! $twoFactor->confirmAction($request->user(), $data['code'] ?? null)) {
            return $back->withErrors(['code' => $twoFactor->whyRefused($request->user(), (string) $data['code'])]);
        }
        $request->session()->forget('t5_topup_ref');
        $addon = \App\Models\Plan::where('code', $data['addon'])->where('kind', 'addon')->where('status', 'active')->firstOrFail();
        $by = $request->user()->name.' <'.$request->user()->email.'>';
        try {
            $r = $bridge->addTopup($data['number'], $addon, $data['free'] === '1', $data['ref'], $by.' ('.$data['reason'].')',
                \App\Models\Line::where('msisdn', $data['number'])->latest('id')->first());
        } catch (Unavailable $e) {
            return $back->withErrors(['line' => 'Telgoo5 did not answer; nothing was sent: '.$e->getMessage()]);
        }
        \Illuminate\Support\Facades\Log::warning('Telgoo5 top-up given by staff', ['number' => '…'.substr($data['number'], -4), 'addon' => $addon->code,
            'free' => $data['free'] === '1', 'ok' => $r['ok'], 'by' => $request->user()->email, 'reason' => $data['reason']]);

        return $r['ok'] ? $back->with('ok', $r['message']) : $back->withErrors(['line' => $r['message']]);
    }

    /**
     * Sync with Telgoo5 (owner, Dec 9 2026): the BSS plans (or data top-ups) next to Telgoo5's list for a state (plan_list;
     * topup_list for top-ups). Flags a missing code, a code Telgoo5 does not offer there, a price or data that differs.
     * Admins can take Telgoo5's price for the ticked ones (syncPrices). Nothing is ever changed in Telgoo5.
     */
    public function plans(Request $request, Client $t5): \Illuminate\View\View
    {
        $kind = $request->query('kind') === 'addon' ? 'addon' : 'plan';
        // every state the BSS serves at once (owner, Dec 10 2026: not one state at a time), or one state
        $state = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) $request->query('state', 'ALL'))) ?: 'ALL';
        $state = strlen($state) === 2 ? $state : 'ALL';
        @set_time_limit(600);   // one Telgoo5 list per state, at Telgoo5's pace

        return view('staff.plans.telgoo5', $this->telgoo5Rows($t5, $kind, $state, $request->boolean('fresh'))
            + ['kind' => $kind, 'state' => $state, 'allStates' => self::servedStates()]);
    }

    /** Take Telgoo5's price for the ticked plans / top-ups (Telgoo5's lists as read on the page, at most 10 minutes old). */
    public function syncPrices(Request $request, Client $t5, \App\Plans\PlanService $plans): RedirectResponse
    {
        $data = $request->validate(['kind' => ['required', 'in:plan,addon'], 'state' => ['required', 'regex:/^([A-Za-z]{2}|ALL)$/'], 'codes' => ['required', 'array'],
            'codes.*' => ['string', 'max:40'], 'existing_lines' => ['required', 'in:next_renewal,immediate'], 'reason' => ['required', 'string', 'min:5', 'max:255']],
            ['codes.required' => 'Tick the ones to take Telgoo5\'s price for.']);
        $state = strtoupper($data['state']);
        $back = redirect()->route('staff.plans.telgoo5', ['kind' => $data['kind'], 'state' => $state]);
        @set_time_limit(600);
        $r = $this->telgoo5Rows($t5, $data['kind'], $state);
        if ($r['error'] && $r['rows'] === []) {
            return $back->withErrors(['sync' => $r['error']]);
        }
        $by = $request->user()->name.' <'.$request->user()->email.'>';
        $done = [];
        foreach ($r['rows'] as $row) {
            if (! in_array($row['plan']->code, $data['codes'], true) || $row['t5_price'] === null || $row['t5_price'] === $row['bss_price']) {
                continue;
            }
            $now = app(\App\Plans\PlanPricing::class)->current($row['plan']);
            $plans->setPrice($row['plan'], ['price' => $row['t5_price'], 'activation_fee' => $now['activation_fee'] ?? 0, 'sim_fee' => $now['sim_fee'] ?? 0],
                null, $data['existing_lines'], $by, $data['reason'].' (price from Telgoo5'.($state === 'ALL' ? ', same in every state offered' : ', '.$state).')');
            $done[] = $row['plan']->code.' $'.number_format(($row['bss_price'] ?? 0) / 100, 2).' → $'.number_format($row['t5_price'] / 100, 2);
        }

        return $back->with('ok', $done ? 'Price taken from Telgoo5: '.implode('; ', $done).'.' : 'Nothing to change: the ticked prices already match.');
    }

    /** @return list<string> the states to read: with an active service ZIP, else with lines in service */
    public static function servedStates(): array
    {
        return array_keys(self::stateZips());
    }

    /**
     * One ZIP per state to ask Telgoo5 with: the service area's first active ZIP; for a state with none (the service
     * area may not be loaded yet), the ZIP of a line in service there (customers loaded from Telgoo5).
     *
     * @return array<string, string> state => ZIP, by state
     */
    public static function stateZips(): array
    {
        static $memo = null;
        if ($memo !== null && ! app()->runningUnitTests()) {
            return $memo;
        }
        $zips = [];
        foreach (\App\Models\ServiceZip::where('active', true)->orderBy('zip')->get(['zip', 'state']) as $z) {
            $zips[strtoupper((string) $z->state)] ??= (string) $z->zip;
        }
        $fromLines = \App\Models\Line::query()->join('customers', 'customers.id', '=', 'lines.customer_id')
            ->whereIn('lines.status', ['active', 'suspended'])->whereNotNull('customers.state')->where('lines.zip', '!=', '00000')
            ->selectRaw('upper(customers.state) as st, min(lines.zip) as zip')->groupBy('st')->get();
        foreach ($fromLines as $r) {
            if (strlen((string) $r->st) === 2 && preg_match('/^\d{5}$/', (string) $r->zip)) {
                $zips[(string) $r->st] ??= (string) $r->zip;
            }
        }
        ksort($zips);

        return $memo = $zips;
    }

    /**
     * Telgoo5's plan (or top-up) list for one state, grouped by plan code; kept 10 minutes so taking prices does not
     * read every state again ($fresh reads now).
     *
     * @return array{zip: ?string, error: ?string, groups: array<string, list<array>>}
     */
    private function telgoo5List(Client $t5, string $kind, string $state, bool $fresh = false): array
    {
        $key = 'telgoo5-list:'.$kind.':'.$state;
        if (! $fresh && is_array($hit = Cache::get($key))) {
            return $hit;
        }
        $zip = self::stateZips()[$state] ?? null;
        if ($kind === 'plan' && $zip === null) {
            return ['zip' => null, 'error' => 'no ZIP in '.$state.' to ask Telgoo5 with (no active service ZIP and no line in service there)', 'groups' => []];
        }
        $r = $kind === 'addon'
            ? $t5->call('/topup', ['action' => 'topup_list', 'topup_type' => 'ALL', 'payment_method' => 'Credit Card', 'state' => $state, 'external_transaction_id' => Bridge::txId('TL')], 40)
            : $t5->call('/plan', ['action' => 'plan_list', 'zip_code' => $zip, 'enrollment_type' => 'NON_LIFELINE', 'is_family_plan' => 'N', 'plan_id' => '',
                'external_transaction_id' => Bridge::txId('PC')], 40);
        if (! $r->ok()) {
            return ['zip' => $zip, 'error' => $state.': '.$r->message(), 'groups' => []];
        }
        // top-ups come grouped (data_plans, topup_plans, ...): one list
        $list = $kind === 'addon' ? collect((array) ($r->get('data') ?? []))->filter(fn ($x) => is_array($x))->flatten(1) : collect((array) ($r->get('data') ?? []));
        $out = ['zip' => $zip, 'error' => null, 'groups' => $list->map(fn ($p) => (array) $p)->groupBy(fn ($p) => trim((string) ($p['plan_code'] ?? '')))
            ->map(fn ($g) => $g->values()->all())->all()];
        Cache::put($key, $out, now()->addMinutes(10));

        return $out;
    }

    /**
     * One row per BSS plan against Telgoo5 in one state, or in every served state ('ALL'). The BSS has one price per
     * plan: Telgoo5's price can be taken when it is the same in every state that offers the plan.
     *
     * @return array{zip: ?string, error: ?string, rows: list<array>, states: list<string>, read_at: string}
     */
    private function telgoo5Rows(Client $t5, string $kind, string $state, bool $fresh = false): array
    {
        $states = $state === 'ALL' ? self::servedStates() : [$state];
        $out = ['zip' => null, 'error' => null, 'rows' => [], 'states' => $states, 'read_at' => now()->format('H:i')];
        if (! $t5->enabled()) {
            return ['error' => 'The Telgoo5 bridge is off (Settings > Integrations > Telgoo5).'] + $out;
        }
        if ($states === []) {
            return ['error' => 'No state to ask Telgoo5 about: no active service ZIP (Service area) and no line in service.'] + $out;
        }
        $lists = [];
        $errors = [];
        foreach ($states as $st) {
            $l = $this->telgoo5List($t5, $kind, $st, $fresh);
            $l['error'] ? $errors[] = $l['error'] : $lists[$st] = $l;
        }
        $out['zip'] = count($states) === 1 ? ($lists[$states[0]]['zip'] ?? null) : null;
        if ($errors) {
            $out['error'] = (count($errors) === count($states) ? 'Telgoo5 did not return its list: ' : 'Not read (left out below): ').implode('; ', $errors);
        }
        if ($lists === []) {
            return $out;
        }
        $read = array_keys($lists);
        $pricing = app(\App\Plans\PlanPricing::class);
        $money = fn (int $c) => '$'.number_format($c / 100, 2);
        foreach (\App\Models\Plan::where('kind', $kind)->whereIn('status', ['active', 'hidden'])->orderBy('display_order')->orderBy('code')->get() as $plan) {
            $code = trim((string) $plan->t5_plan_code);
            $net = \App\Models\Plan::NETWORKS[($plan->networks ?? [])[0] ?? ''] ?? null;
            $found = [];
            foreach ($lists as $st => $l) {
                $theirs = $code === '' ? null : collect($l['groups'][$code] ?? [])->first(fn ($p) => in_array(strtoupper((string) ($p['plan_state'] ?? '')), ['', $st], true)
                    && ($kind === 'plan' || $net === null || Bridge::network((string) ($p['carrier'] ?? '')) === $net));
                if ($theirs) {
                    $found[$st] = $theirs;
                }
            }
            $prices = array_filter(array_map(function ($p) use ($kind) {
                $raw = $kind === 'addon' ? ($p['amount'] ?? null) : ($p['total_plan_price'] ?? null);

                return is_numeric($raw) ? (int) round((float) $raw * 100) : null;
            }, $found), fn ($v) => $v !== null);
            $distinct = array_values(array_unique($prices));
            $t5Price = count($distinct) === 1 ? $distinct[0] : null;
            $first = $found ? reset($found) : null;
            $t5Name = (string) ($first['plan_name'] ?? $first['details'] ?? $first['description'] ?? '');
            $missing = array_values(array_diff($read, array_keys($found)));
            $bssPrice = $pricing->current($plan, count($read) === 1 ? $read[0] : null)['price'] ?? null;
            $names = collect($found)->map(fn ($p) => (string) ($p['plan_name'] ?? ''))->filter();
            $flags = array_values(array_filter([
                $code === '' ? 'no Telgoo5 code' : null,
                $code !== '' && $found === [] ? 'Telgoo5 does not offer code '.$code.' in '.(count($read) === 1 ? $read[0] : 'any of the '.count($read).' states') : null,
                $code !== '' && $found !== [] && $missing ? 'not offered in '.implode(', ', $missing) : null,
                count($distinct) > 1 ? 'Telgoo5\'s price differs by state: '.collect($prices)->map(fn ($c, $st) => $st.' '.$money($c))->implode(', ') : null,
                $t5Price !== null && $bssPrice !== null && $t5Price !== $bssPrice ? 'price differs' : null,
                $kind === 'plan' && $names->contains(fn ($n) => ! self::sameAllowance((string) $plan->name, $n)) ? 'data in the names differs' : null,
            ]));
            $out['rows'][] = ['plan' => $plan, 'code' => $code, 't5_name' => $t5Name, 't5' => $first, 'bss_price' => $bssPrice, 't5_price' => $t5Price,
                'prices' => $prices, 'states_found' => count($found), 'flags' => $flags,
                // which carrier: the BSS plan's network and carrier plans, and the carrier Telgoo5 lists the plan under
                'networks' => collect($plan->networks ?? [])->map(fn ($n) => \App\Models\Plan::NETWORKS[$n] ?? strtoupper((string) $n))->values()->all(),
                'mappings' => $plan->activeMappings()->load('carrier', 'carrierPlan'),
                't5_carriers' => collect($found)->map(fn ($p) => trim((string) ($p['carrier'] ?? '')))->filter()->unique()->values()->all()];
        }

        return $out;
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
