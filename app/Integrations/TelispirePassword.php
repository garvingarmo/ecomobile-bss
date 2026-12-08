<?php

namespace App\Integrations;

use App\Models\Integration;
use App\Models\SettingChange;
use App\Suppliers\Telispire\Client;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Telispire password rotation (owner, Dec 8 2026): Telispire locks the user when its password is older than 30 days,
 * so the BSS changes it on the 1st of every month (and catches up when a run was missed) and keeps the new one as the
 * integration's key (encrypted, never shown).
 *
 * Never loses the password: the new one is saved (encrypted, "pending") BEFORE Telispire is asked to change it. If
 * Telispire's answer is lost, the next run signs in with the pending one to learn which password is valid.
 * The Telispire user must be used by the BSS only: any other system using it would be locked out on the 1st.
 */
final class TelispirePassword
{
    public const ENV = 'SUPPLIER_TELISPIRE_PASSWORD';

    public const PENDING = 'SUPPLIER_TELISPIRE_PASSWORD_PENDING';

    public const LAST = 'telispire-password:last';

    /** Changed on the 1st; a later run changes it when the last change is this many days old (missed run). */
    public const CATCH_UP_DAYS = 25;

    /** @return array{tone: string, title: string, detail: string, changed: bool} */
    public function run(bool $force, string $by): array
    {
        return Cache::lock('telispire-password-rotation', 120)->block(5, fn () => $this->rotate($force, $by));
    }

    private function rotate(bool $force, string $by): array
    {
        $row = Integration::firstOrNew(['key' => 'telispire']);
        $secrets = (array) ($row->secrets ?? []);
        $meta = (array) ($row->secrets_meta ?? []);
        $config = config('suppliers.telispire');
        if ((string) ($config['username'] ?? '') === '' || (string) ($config['password'] ?? '') === '') {
            return ['tone' => 'neutral', 'title' => 'Not set up', 'detail' => 'Enter the Telispire username and password first.', 'changed' => false];
        }

        // A change whose answer was lost: find out which password Telispire has now.
        if (isset($secrets[self::PENDING])) {
            $pending = $secrets[self::PENDING];
            if ($this->signsIn($config, $pending)) {
                $this->promote($row, $pending, $by, 'recovered after a lost answer', null);

                return $this->done('ok', 'Password changed', 'The last change had gone through at Telispire (its answer was lost); the new password is now kept.', true);
            }
            if (! $this->signsIn($config, (string) $config['password'])) {
                return $this->done('bad', 'Sign-in refused with both passwords', 'Neither the current nor the pending password signs in. Reset the password with Telispire and enter it under Keys.', false);
            }
            unset($secrets[self::PENDING]);
            $row->forceFill(['secrets' => $secrets])->save();
        }

        $last = isset($meta[self::ENV]['at']) ? \Illuminate\Support\Carbon::parse($meta[self::ENV]['at']) : null;
        $due = $force || now()->day === 1 && ($last === null || ! $last->isToday())
            || $last === null || $last->lt(now()->subDays(self::CATCH_UP_DAYS));
        if (! $due) {
            return ['tone' => 'neutral', 'title' => 'Not due', 'detail' => 'Last changed '.$last->toDateString().'.', 'changed' => false];
        }

        $new = self::generate();
        $secrets[self::PENDING] = $new;   // kept before asking Telispire: never lost
        $row->forceFill(['secrets' => $secrets])->save();
        try {
            $r = (new Client($config))->changePassword($new);
        } catch (Throwable $e) {
            return $this->done('bad', 'No answer from Telispire', 'The change may or may not have gone through; the next run checks which password signs in. '.mb_substr($e->getMessage(), 0, 200), false);
        }
        if ($r['hasError']) {
            $row = $row->fresh();
            $s = (array) $row->secrets;
            unset($s[self::PENDING]);
            $row->forceFill(['secrets' => $s])->save();

            return $this->done('bad', 'Telispire refused the change', trim('HTTP '.$r['http'].'. '.($r['fault'] ?? $r['message'])).' The current password is unchanged.', false);
        }
        $this->promote($row->fresh(), $new, $by, $force ? 'changed by staff' : 'monthly change', $r['expires']);
        $config['password'] = $new;
        $check = $this->signsIn($config, $new) ? ' Sign-in with the new password checked.' : ' Warning: sign-in with the new password did not pass; press Test.';

        return $this->done('ok', 'Password changed', 'Telispire accepted the new password'.($r['expires'] ? ', valid until '.substr($r['expires'], 0, 10) : '').'.'.$check, true);
    }

    private function signsIn(array $config, string $password): bool
    {
        try {
            return (new Client(['password' => $password] + $config))->validate()['ok'];
        } catch (Throwable) {
            return false;
        }
    }

    private function promote(Integration $row, string $password, string $by, string $why, ?string $expires): void
    {
        DB::transaction(function () use ($row, $password, $by, $why, $expires) {
            $secrets = (array) $row->secrets;
            $meta = (array) $row->secrets_meta;
            $old = isset($meta[self::ENV]) ? 'entered on the page ('.$meta[self::ENV]['length'].' characters)' : 'in .env';
            $secrets[self::ENV] = $password;
            unset($secrets[self::PENDING]);
            $meta[self::ENV] = ['length' => strlen($password), 'by' => $by, 'at' => now()->toIso8601String(), 'expires' => $expires];
            $row->forceFill(['secrets' => $secrets, 'secrets_meta' => $meta, 'updated_by' => mb_substr($by, 0, 150)])->save();
            SettingChange::create(['key' => 'integration.telispire.'.self::ENV, 'old_value' => $old,
                'new_value' => 'changed at Telispire ('.strlen($password).' characters)', 'by' => mb_substr($by, 0, 150), 'reason' => 'Telispire password: '.$why]);
        });
        Integrations::forget();
        Integrations::apply();
    }

    private function done(string $tone, string $title, string $detail, bool $changed): array
    {
        $r = ['tone' => $tone, 'title' => $title, 'detail' => $detail, 'changed' => $changed];
        Cache::put(self::LAST, $r + ['at' => now()->toIso8601String()], now()->addDays(90));
        $tone === 'bad' ? Log::error('Telispire password: '.$title, ['detail' => $detail]) : Log::warning('Telispire password: '.$title);

        return $r;
    }

    /** 20 characters: upper and lower case letters, digits and symbols (one of each at least); no look-alikes. */
    public static function generate(): string
    {
        $sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '!#$%*-_=+?'];
        $chars = array_map(fn ($s) => $s[random_int(0, strlen($s) - 1)], $sets);
        $all = implode('', $sets);
        while (count($chars) < 20) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }
}
