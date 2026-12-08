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

    /** "status: active (BSS) / suspended (Telgoo5), …" */
    public static function describe(array $diff): string
    {
        $names = ['status' => 'status', 'paid_through' => 'paid through', 'iccid' => 'SIM', 'imei' => 'IMEI'];

        return implode('; ', array_map(fn ($k, $v) => ($names[$k] ?? $k).': '.($v[0] ?? '–').' in the BSS, '.($v[1] ?? '–').' in Telgoo5', array_keys($diff), $diff));
    }
}
