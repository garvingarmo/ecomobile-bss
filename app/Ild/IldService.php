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
            $pin = $this->nip->findPin($mdn);
            if ($pin === null) {
                $r = $this->nip->createAccount($mdn);
                if (! $r['ok']) {
                    return $this->failed($acct, $line, 'PIN not created: '.$r['message'], $by);
                }
                $pin = (string) ($r['data']['pin'] ?? '') ?: $mdn;   // EcoMobile's PINs are the line's number at creation
                $steps[] = 'PIN created';
            } else {
                $steps[] = 'PIN found';
            }
            $acct->update(['pin' => $pin]);
        }
        if ($acct->registered_msisdn !== $mdn) {
            $r = $this->nip->register((string) $acct->pin, $mdn);
            if (! $r['ok'] && stripos($r['message'], 'already') === false) {
                return $this->failed($acct, $line, 'Number not linked to the PIN: '.$r['message'], $by);
            }
            $steps[] = ($acct->registered_msisdn ? 'number changed: ' : 'number linked: ').$mdn;
            // the old number stays registered until NetworkIP's documentation gives the call to remove it
        }
        $acct->update(['registered_msisdn' => $mdn, 'status' => 'active', 'last_error' => null, 'attempts' => 0, 'next_try_at' => null]);
        LineEvent::create(['line_id' => $line->id, 'event' => 'ild', 'summary' => 'International calling: '.implode('; ', $steps), 'by' => mb_substr($by, 0, 150)]);

        return implode('; ', $steps);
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
