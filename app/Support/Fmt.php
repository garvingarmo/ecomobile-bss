<?php

namespace App\Support;

use DateTimeInterface;

/** One way to write money, data, dates and allowances on every staff page. */
final class Fmt
{
    public static function money(?int $cents, string $none = '–'): string
    {
        return $cents === null ? $none : '$'.number_format($cents / 100, 2);
    }

    /** MB as people say it: whole GB as "1 GB", otherwise MB with thousands ("30,000 MB"). */
    public static function data(?int $mb, string $none = '–'): string
    {
        if ($mb === null) {
            return $none;
        }
        if ($mb >= 1024 && $mb % 1024 === 0) {
            return number_format($mb / 1024).' GB';
        }

        return number_format($mb).' MB';
    }

    public static function date(?DateTimeInterface $d, string $none = '–'): string
    {
        return $d === null ? $none : $d->format('M j, Y');
    }

    public static function dateTime(?DateTimeInterface $d, string $none = '–'): string
    {
        return $d === null ? $none : $d->format('M j, Y g:i A');
    }

    /** A 10-digit number as (619) 555-0101; anything else as given. */
    public static function phone(?string $n, string $none = '–'): string
    {
        $n = trim((string) $n);

        return $n === '' ? $none : (preg_replace('/^(\d{3})(\d{3})(\d{4})$/', '($1) $2-$3', $n) ?? $n);
    }

    public static function number(?int $n, string $none = '–'): string
    {
        return $n === null ? $none : number_format($n);
    }

    /**
     * Talk, text and data in words, for an EcoMobile plan or a carrier plan:
     * "Unlimited talk and text · 1 GB high speed, then 128 kbps".
     */
    public static function allowance(object $p): string
    {
        $talk = $p->unlimited_talk ? 'unlimited' : ($p->talk_minutes !== null ? number_format($p->talk_minutes).' min' : null);
        $text = $p->unlimited_text ? 'unlimited' : ($p->texts !== null ? number_format($p->texts).' texts' : null);
        $voice = match (true) {
            $talk === 'unlimited' && $text === 'unlimited' => 'Unlimited talk and text',
            default => implode(' · ', array_filter([$talk === 'unlimited' ? 'Unlimited talk' : ($talk ? $talk.' talk' : null),
                $text === 'unlimited' ? 'unlimited text' : $text])),
        };
        $after = $p->after_high_speed ?? null;
        $data = match (true) {
            (bool) $p->unlimited_data => 'unlimited data'.($p->high_speed_mb ? ' ('.self::data($p->high_speed_mb).' high speed)' : ''),
            $p->high_speed_mb !== null && $p->high_speed_mb > 0 => self::data($p->high_speed_mb).' high speed'.($after ? ', then '.$after : ($p->data_mb && $p->data_mb > $p->high_speed_mb ? ', then slower up to '.self::data($p->data_mb) : '')),
            $p->data_mb !== null && $p->data_mb > 0 => self::data($p->data_mb).' data',
            default => 'no data',
        };

        return implode(' · ', array_filter([$voice, $data]));
    }

    /** Badge colour for any status word in the BSS. */
    public static function tone(?string $status): string
    {
        return match (strtolower((string) $status)) {
            'live', 'active', 'on', 'ok', 'success', 'done', 'in_stock', 'available', 'reachable', 'yes', 'sent', 'published' => 'ok',
            'draft', 'unconfirmed', 'onboarding', 'planned', 'paused', 'waiting', 'sending', 'hidden', 'warning', 'reserved',
            'check', 'sandbox', 'not_published', 'manual', 'pending', 'restricted', 'warn', 'suspended', 'activating', 'porting', 'pending_payment', 'hotlined' => 'warn',
            'retired', 'off', 'failed', 'problem', 'down', 'unclear', 'expired', 'void', 'refused', 'bad', 'no', 'deactivated' => 'bad',
            'used', 'unknown', 'info' => 'info',
            default => 'neutral',
        };
    }

    /** A status badge as HTML, for values inside x-facts. */
    public static function badge(?string $status, ?string $label = null): \Illuminate\Support\HtmlString
    {
        return new \Illuminate\Support\HtmlString('<span class="badge '.self::tone($status).'">'.e($label ?? self::label($status)).'</span>');
    }

    public static function label(?string $status): string
    {
        return str_replace('_', ' ', (string) $status);
    }
}
