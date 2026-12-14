<?php

namespace App\Lines;

use App\Models\Customer;
use App\Models\Line;
use App\Models\LineEvent;

/**
 * Who runs a line (owner, Dec 14 2026): Telgoo5 (its changes go through Telgoo5) or the BSS (straight to the carrier).
 * A line is Telgoo5's when the line or its account says so, so an account switched to the BSS takes its lines with it.
 * A line moved to the BSS keeps its Telgoo5 IDs; what the BSS still needs to run it is noted on the line.
 */
final class RunBy
{
    /** @return string|null what the line still misses to be run by the BSS (null = nothing) */
    public static function switchLine(Line $line, string $to, string $by, string $why = ''): ?string
    {
        if (! in_array($to, ['telgoo5', 'bss'], true) || $line->managed_by === $to) {
            return null;
        }
        $line->update(['managed_by' => $to]);
        $missing = $to === 'bss' ? self::missing($line->fresh()) : null;
        if ($missing) {
            $line->update(['attention' => mb_substr('Now run by the BSS; still to set: '.$missing.'. Check with Live status.', 0, 255)]);
        }
        LineEvent::create(['line_id' => $line->id, 'event' => 'run_by', 'by' => mb_substr($by, 0, 150),
            'summary' => mb_substr(($to === 'bss' ? 'Now run by the BSS (changes go straight to '.$line->carrier?->name.')' : 'Now run by Telgoo5 (changes go through Telgoo5)')
                .($why !== '' ? ': '.$why : ''), 0, 255),
            'detail' => array_filter(['missing' => $missing])]);

        return $missing;
    }

    /** The account and every line on it. */
    public static function switchAccount(Customer $customer, string $to, string $by): int
    {
        $customer->update(['managed_by' => $to]);
        $n = 0;
        foreach ($customer->lines()->where('managed_by', '!=', $to)->get() as $line) {
            self::switchLine($line, $to, $by, 'the account was switched');
            $n++;
        }

        return $n;
    }

    /** What a line needs from the BSS to be renewed, suspended and changed at the carrier. */
    public static function missing(Line $line): ?string
    {
        $m = array_keys(array_filter([
            'the number' => ! $line->msisdn,
            'the carrier plan' => ! $line->carrier_plan_id,
            'the billing code' => ! $line->billing_code_id,
            'the paid-through date' => ! $line->paid_through,
            'a plan with this carrier' => $line->plan && ! $line->plan->activeMappings()->contains(fn ($x) => $x->carrier_id === $line->carrier_id),
        ]));

        return $m ? implode(', ', $m) : null;
    }
}
