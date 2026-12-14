<?php

namespace App\Api;

use App\Models\Carrier;
use App\Models\Line;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Plan;

/**
 * What the BSS API says, in neutral words: networks (T-Mobile, AT&T, Verizon), never an aggregator's or the current
 * activation system's name, and never its field names. Messages from the line engine are cleaned the same way.
 */
final class Neutral
{
    public const NETWORKS = ['tmo' => 'T-Mobile', 'att' => 'AT&T', 'vzw' => 'Verizon'];

    public static function text(?string $s): ?string
    {
        if ($s === null) {
            return null;
        }
        static $names = null;
        $names ??= array_values(array_unique(array_filter(array_merge(Carrier::pluck('name')->all(), Carrier::pluck('code')->all(),
            ['Telgoo5', 'Telgoo', 'VCare', 'PWG', 'BlueConnects', 'Blue Connects', 'Telispire', '321 Communications', 'APEX']), fn ($n) => strlen((string) $n) >= 3)));
        usort($names, fn ($a, $b) => strlen($b) <=> strlen($a));
        foreach ($names as $n) {
            $s = preg_replace('/\b'.preg_quote($n, '/').'\b(\'s)?/i', 'the network', $s);
        }

        return preg_replace('/\bthe network\'s portal\b/i', 'the network', ucfirst((string) $s));
    }

    public static function network(Carrier $c): string
    {
        return (string) (($c->networks ?? [])[0] ?? 'tmo');
    }

    /** The carrier that takes new BSS activations on a network (live or sandbox, handled by the BSS). */
    public static function carrierFor(string $network): ?Carrier
    {
        $t5 = app(\App\Telgoo5\Activation::class);

        return Carrier::whereIn('status', ['live', 'sandbox'])->get()
            ->filter(fn (Carrier $c) => $c->handled_by === 'bss' || $t5->routes($c))
            ->sortBy(fn (Carrier $c) => $c->handled_by === 'bss' ? 1 : 0)   // through Telgoo5 first while it is on (owner, Dec 8 2026)
            ->first(fn (Carrier $c) => in_array($network, (array) $c->networks, true));
    }

    public static function order(Order $o): array
    {
        $o->loadMissing(['lines.carrier', 'lines.plan', 'customerRecord']);

        return ['id' => $o->id, 'reference' => $o->reference, 'kind' => $o->kind, 'status' => $o->status, 'message' => self::text($o->message),
            'paid' => $o->paid, 'retail_cents' => $o->retail_cents,
            'customer' => $o->customerRecord ? ['account' => $o->customerRecord->account_number, 'status' => $o->customerRecord->status] : null,
            'lines' => $o->lines->map(fn (OrderLine $l) => ['line_no' => $l->line_no, 'status' => $l->status, 'network' => self::network($l->carrier),
                'plan' => $l->plan->code, 'retail_cents' => $l->retail_cents, 'esim' => $l->is_esim, 'iccid' => $l->iccid, 'number' => $l->msisdn,
                'port_number' => $l->port_number, 'wifi_calling' => $l->wifi_calling, 'message' => self::text($l->message)])->values()->all(),
            'created_at' => $o->created_at->toIso8601String()];
    }

    public static function line(Line $l): array
    {
        $l->loadMissing(['carrier', 'plan', 'customer', 'portIn']);

        // enrollment_id: the BSS's permanent ID of the line (EN + 7 digits; never changes on a number change, SIM swap or
        // eSIM re-issue); legacy_enrollment_id: the earlier activation system's ID, for lines that came from it (Dec 14 2026)
        return ['enrollment_id' => $l->enrollment_id, 'legacy_enrollment_id' => $l->t5_enrollment_id,
            'number' => $l->msisdn, 'former_number' => $l->msisdn ? null : ($l->t5_data['former_mdn'] ?? null), 'status' => $l->status, 'network' => self::network($l->carrier), 'plan' => $l->plan->code,
            'plan_name' => $l->plan->name, 'paid_through' => $l->paid_through?->toIso8601String(), 'hotlined' => (bool) $l->hotlined,
            'wifi_calling' => $l->wifi_calling, 'iccid' => $l->iccid, 'imei' => $l->imei,
            'account' => $l->customer?->account_number, 'activated_at' => $l->activated_at?->toIso8601String(),
            'port' => $l->portIn ? ['status' => $l->portIn->status, 'message' => self::text($l->portIn->carrier_status)] : null,
            'attention' => self::text($l->attention)];
    }

    public static function error(string $code, string $message, array $fields = [], int $status = 422): \Illuminate\Http\JsonResponse
    {
        return response()->json(['error' => array_filter(['code' => $code, 'message' => self::text($message),
            'fields' => $fields ? array_map(fn ($m) => self::text(is_array($m) ? $m[0] : $m), $fields) : null])], $status);
    }

    /** A plan by its code, active. */
    public static function plan(string $code): ?Plan
    {
        return Plan::where('status', 'active')->where('kind', 'plan')->where(fn ($q) => $q->where('code', $code)->orWhere('portal_plan_id', $code))->first();
    }
}
