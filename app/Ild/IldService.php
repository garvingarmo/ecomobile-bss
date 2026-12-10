<?php

namespace App\Ild;

use App\Models\IldAccount;
use App\Models\Line;
use App\Models\LineEvent;
use App\Models\Plan;

/**
 * Every line has a NetworkIP PIN in its profile, used or not, linked to its phone number (owner, Dec 9 2026). The BSS
 * keeps it for the lines it runs on the carriers in config services.networkip.carriers (PWG); for lines Telgoo5 runs,
 * Telgoo5 does it. A failed step is tried again by ild:ensure (every 15 minutes, slower after each failure).
 */
class IldService
{
    /** The first NetworkIP account ID for lines the BSS activates (owner, Dec 10 2026). */
    public const FIRST_ACCOUNT = 20000001;

    public function __construct(private NetworkIp $nip)
    {
    }

    public function applies(Line $line): bool
    {
        return $this->nip->enabled() && ! $line->byTelgoo5() && strlen((string) $line->msisdn) === 10
            && in_array($line->carrier?->code, (array) config('services.networkip.carriers', ['pwg']), true)
            && in_array($line->status, ['active', 'pending_payment', 'hotlined', 'suspended'], true);
    }

    /** Create the PIN if missing and link it to the line's current number. Returns a short result. */
    public function ensure(Line $line, string $by = 'ild:ensure'): string
    {
        if (! $this->applies($line)) {
            return 'not needed';
        }
        $acct = IldAccount::firstOrCreate(['line_id' => $line->id]);
        $mdn = (string) $line->msisdn;
        if ($acct->status === 'active' && $acct->pin && $acct->registered_msisdn === $mdn) {
            return 'in step';
        }
        $steps = [];
        if (! $acct->pin) {
            // direct BSS activations: EcoMobile's own account IDs, 20000001 upward (owner, Dec 10 2026); Telgoo5's lines keep
            // Telgoo5's numbering. One per line's NetworkIP record, so the same ID is asked for again after a failure.
            $account = (string) (self::FIRST_ACCOUNT - 1 + $acct->id);
            $r = $this->nip->createAccount($account, (string) $line->enrollment_id);
            if (! $r['ok'] && $r['fault'] !== '2003') {   // 2003: already made by an earlier try
                return $this->failed($acct, $line, 'Account '.$account.' not created: '.$r['message'], $by);
            }
            $acct->update(['pin' => $account, 'netip_account_id' => $account]);
            $steps[] = 'account '.$account.' created';
        }
        if ($acct->registered_msisdn !== $mdn) {
            // a number change: the old number comes off the account first (removeRegisteredPhoneNumber)
            if ($acct->registered_msisdn) {
                $old = $this->nip->unregister((string) $acct->pin, (string) $acct->registered_msisdn);
                if (! $old['ok'] && ! in_array($old['fault'], ['7015', '7019'], true)) {
                    return $this->failed($acct, $line, 'Old number '.$acct->registered_msisdn.' not removed from the PIN: '.$old['message'], $by);
                }
                $steps[] = 'old number removed: '.$acct->registered_msisdn;
            }
            $r = $this->nip->register((string) $acct->pin, $mdn);
            if (! $r['ok'] && $r['fault'] !== '2003') {   // 2003: already registered to it
                return $this->failed($acct, $line, 'Number not linked to the PIN: '.$r['message'], $by);
            }
            $steps[] = ($acct->registered_msisdn ? 'number changed: ' : 'number linked: ').$mdn;
        }
        $acct->update(['registered_msisdn' => $mdn, 'status' => 'active', 'last_error' => null, 'attempts' => 0, 'next_try_at' => null]);
        if ($steps) {
            LineEvent::create(['line_id' => $line->id, 'event' => 'ild', 'summary' => 'International calling: '.implode('; ', $steps), 'by' => mb_substr($by, 0, 150)]);
        }
        if ($b = $this->bundle($line, $acct, $by)) {
            $steps[] = $b;
        }

        return implode('; ', $steps) ?: 'in step';
    }

    /**
     * What a line change means at NetworkIP (owner, Dec 10 2026): in service -> account + number (ensure); deactivated ->
     * the number comes off the account (removeRegisteredPhoneNumber), the account stays tied to the enrollment for a
     * reactivation.
     */
    public function sync(Line $line, string $by = 'line change'): string
    {
        if ($line->status === 'deactivated') {
            return $this->release($line, $by);
        }

        return $this->ensure($line, $by);
    }

    public function release(Line $line, string $by = 'line change'): string
    {
        $acct = IldAccount::where('line_id', $line->id)->first();
        if (! $this->nip->enabled() || $line->byTelgoo5() || ! $acct?->pin || ! $acct->registered_msisdn) {
            return 'not needed';
        }
        $r = $this->nip->unregister((string) $acct->pin, (string) $acct->registered_msisdn);
        if (! $r['ok'] && ! in_array($r['fault'], ['7015', '7019'], true)) {
            return $this->failed($acct, $line, 'Number '.$acct->registered_msisdn.' not removed from the PIN: '.$r['message'], $by);
        }
        LineEvent::create(['line_id' => $line->id, 'event' => 'ild', 'summary' => 'International calling: number '.$acct->registered_msisdn.' removed (line deactivated); the account stays',
            'by' => mb_substr($by, 0, 150)]);
        $acct->update(['registered_msisdn' => null, 'status' => 'released', 'last_error' => null, 'attempts' => 0, 'next_try_at' => null]);

        return 'number removed';
    }

    /**
     * International calling bundled in the line's plan (bundled top-ups, owner Dec 9 2026): requestAccountReload, free,
     * once per plan period ("activation": once ever; "activation_renewal": each period, keyed by the paid-through date).
     */
    private function bundle(Line $line, IldAccount $acct, string $by): ?string
    {
        if (! $line->paid_through || ! in_array($line->status, ['active', 'hotlined'], true)) {
            return null;
        }
        $done = [];
        foreach ($line->plan?->linkedAddons ?? [] as $addon) {
            if ($addon->addon_type !== 'ild' || ! in_array($addon->ild_kind, ['unlimited', 'paygo', 'promo'], true)) {
                continue;
            }
            $period = $addon->pivot->given === 'activation' ? 'first' : $line->paid_through->toDateString();
            $key = $addon->code.'@'.$period;
            if (LineEvent::where('line_id', $line->id)->where('event', 'ild_bundle')->where('summary', 'like', '%['.$key.']%')->exists()) {
                continue;
            }
            $amount = (app(\App\Plans\PlanPricing::class)->current($addon)['price'] ?? 0) / 100;
            $r = $this->nip->reload((string) $acct->pin, $addon->ild_kind, $amount);
            LineEvent::create(['line_id' => $line->id, 'event' => $r['ok'] ? 'ild_bundle' : 'step_failed',
                'summary' => ($r['ok'] ? $addon->name.' given with the plan ['.$key.']' : 'Bundled '.$addon->name.' not given: '.mb_substr($r['message'], 0, 150)),
                'by' => mb_substr($by, 0, 150)]);
            $done[] = $r['ok'] ? $addon->name.' given' : $addon->name.' failed';
        }

        return $done ? implode(', ', $done) : null;
    }

    /** An international calling top-up (Unlimited, PayGo or Promo) on the line's PIN; $free: payment skipped (staff). */
    public function topUp(Line $line, Plan $addon, bool $free, string $by): array
    {
        if ($addon->kind !== 'addon' || $addon->addon_type !== 'ild' || ! in_array($addon->ild_kind, ['unlimited', 'paygo', 'promo'], true)) {
            return ['ok' => false, 'message' => 'Not an international calling top-up (Unlimited, PayGo or Promo).'];
        }
        $this->ensure($line, $by);
        $acct = IldAccount::where('line_id', $line->id)->first();
        if (! $acct?->pin || $acct->status !== 'active') {
            return ['ok' => false, 'message' => 'The line has no working international calling PIN yet'.($acct?->last_error ? ': '.$acct->last_error : '.')];
        }
        $amount = (app(\App\Plans\PlanPricing::class)->current($addon)['price'] ?? 0) / 100;
        $r = $this->nip->reload((string) $acct->pin, $addon->ild_kind, $amount);
        LineEvent::create(['line_id' => $line->id, 'event' => $r['ok'] ? 'topup_added' : 'step_failed',
            'summary' => ($r['ok'] ? '' : 'Not done: ').$addon->name.($free ? ' given free (payment skipped)' : ' added').($r['ok'] ? '' : ': '.mb_substr($r['message'], 0, 150)),
            'detail' => ['addon' => $addon->code, 'free' => $free, 'kind' => $addon->ild_kind], 'by' => mb_substr($by, 0, 150)]);

        return ['ok' => $r['ok'], 'message' => $r['ok'] ? $addon->name.($free ? ' given free.' : ' added.') : 'NetworkIP refused it: '.$r['message']];
    }

    /** Lines due a (re)try: no PIN yet, failed and due, or the number changed. */
    public function run(int $limit = 50): array
    {
        $out = ['checked' => 0, 'done' => 0, 'failed' => 0];
        if (! $this->nip->enabled()) {
            return $out;
        }
        $lines = Line::with(['carrier', 'customer'])->whereIn('status', ['active', 'pending_payment', 'hotlined', 'suspended'])->whereNotNull('msisdn')
            ->where('managed_by', 'bss')->whereHas('carrier', fn ($q) => $q->whereIn('code', (array) config('services.networkip.carriers', ['pwg'])))
            ->where(fn ($q) => $q->whereDoesntHave('ildAccount')->orWhereHas('ildAccount', fn ($a) => $a->where(fn ($w) => $w->where('status', '!=', 'active')
                ->orWhereColumn('registered_msisdn', '!=', 'lines.msisdn'))->where(fn ($w) => $w->whereNull('next_try_at')->orWhere('next_try_at', '<=', now()))))
            ->limit($limit)->get();
        foreach ($lines as $line) {
            $out['checked']++;
            $r = $this->ensure($line);
            str_starts_with($r, 'failed') ? $out['failed']++ : $out['done']++;
        }

        return $out;
    }

    private function failed(IldAccount $acct, Line $line, string $why, string $by): string
    {
        $n = $acct->attempts + 1;
        $acct->update(['status' => 'failed', 'last_error' => mb_substr($why, 0, 255), 'attempts' => $n, 'next_try_at' => now()->addMinutes(min(360, 15 * $n))]);
        LineEvent::create(['line_id' => $line->id, 'event' => 'step_failed', 'summary' => 'International calling: '.mb_substr($why, 0, 200), 'by' => mb_substr($by, 0, 150)]);

        return 'failed: '.$why;
    }
}
