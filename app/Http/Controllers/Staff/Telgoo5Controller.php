<?php

namespace App\Http\Controllers\Staff;

use App\Models\Line;
use App\Telgoo5\Bridge;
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

        return view('staff.telgoo5-lookup', ['api' => $api, 'raw' => $raw, 'live' => $bridge->live(strtoupper((string) $d['enrollment_id'])), 'line' => $line?->fresh()] + $out);
    }

    /** "status: active (BSS) / suspended (Telgoo5), …" */
    public static function describe(array $diff): string
    {
        $names = ['status' => 'status', 'paid_through' => 'paid through', 'iccid' => 'SIM', 'imei' => 'IMEI'];

        return implode('; ', array_map(fn ($k, $v) => ($names[$k] ?? $k).': '.($v[0] ?? '–').' in the BSS, '.($v[1] ?? '–').' in Telgoo5', array_keys($diff), $diff));
    }
}
