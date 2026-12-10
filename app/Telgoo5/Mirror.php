<?php

namespace App\Telgoo5;

use App\Models\Carrier;
use App\Models\Customer;
use App\Models\Line;
use App\Models\LineEvent;
use App\Models\Plan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One profile for every customer (owner, Dec 9 2026): a customer still run by Telgoo5 has a BSS copy of its account and
 * lines, flagged managed_by = telgoo5. The profile, search and history work the same; actions on a flagged line go to
 * Telgoo5 instead of the BSS. Telgoo5 wins: the copy is refreshed from customer_info when the profile opens.
 *
 * Only copies flagged as run by Telgoo5 are overwritten. A line the BSS runs that also exists in Telgoo5 is compared
 * only (Bridge::compare), never changed from here.
 */
class Mirror
{
    public const BY = 'telgoo5 sync';

    /** @param  array<string, mixed>  $d  one customer_info row */
    public function sync(array $d, string $by = self::BY, bool $groupByAccount = false, bool $live = true): Line
    {
        return DB::transaction(function () use ($d, $by, $groupByAccount, $live) {
            $e = strtoupper(trim((string) ($d['enrollment_id'] ?? '')));
            $mdn = Bridge::ten((string) ($d['mdn'] ?? ''));
            // the same line: by its enrollment ID. A number alone matches only a line that has no Telgoo5 enrollment (one the
            // BSS runs): Telgoo5 reuses numbers, so a past customer's number may belong to someone else's line today.
            $line = $e !== '' ? Line::where('t5_enrollment_id', $e)->first() : null;
            if ($line === null && $mdn !== '') {
                $line = Line::where('msisdn', $mdn)->where(fn ($q) => $q->whereNull('t5_enrollment_id')->orWhere('t5_enrollment_id', $e === '' ? '-' : $e))->first();
            }
            if ($line && $line->managed_by !== 'telgoo5' && $line->customer?->managed_by !== 'telgoo5') {
                app(Bridge::class)->compare($line, $d);   // the BSS runs it: compared only

                return $line;
            }
            $before = $line?->customer;
            $customer = $this->customer($d, $line, $groupByAccount);
            $line = $this->line($d, $customer, $line, $by, $live);
            $this->settle($customer);
            // the main line lists its members (child_info): copies already in the BSS join this account
            foreach ((array) ($d['child_info'] ?? []) as $child) {
                $cm = Bridge::ten((string) (((array) $child)['mdn'] ?? ''));
                $member = $cm !== '' && $cm !== Bridge::ten((string) ($d['mdn'] ?? '')) ? Line::where('msisdn', $cm)->where('managed_by', 'telgoo5')->first() : null;
                if ($member && $member->customer_id !== $customer->id) {
                    $was = $member->customer;
                    $member->update(['customer_id' => $customer->id]);
                    LineEvent::create(['line_id' => $member->id, 'event' => 'account_changed', 'summary' => 'Joined the family account '.$customer->fresh()->account_number
                        .' (Telgoo5: main line '.Bridge::ten((string) $d['mdn']).')', 'by' => $by]);
                    if ($was && ! $was->lines()->exists()) {
                        $was->update(['status' => 'closed']);
                    }
                }
            }
            // a family member joined its main line's account: the account it leaves is closed once empty
            if ($before && $before->id !== $customer->id) {
                LineEvent::create(['line_id' => $line->id, 'event' => 'account_changed', 'summary' => 'Joined the family account '.$customer->fresh()->account_number
                    .' (Telgoo5: main line '.Bridge::ten((string) ($d['parent_info']['telephone_number'] ?? '')).')', 'by' => $by]);
                if (! $before->lines()->exists()) {
                    $before->update(['status' => 'closed']);
                }
            }

            return $line;
        });
    }

    /** The account the line belongs to: its own, the family main line's, or by Telgoo5's customer ID; else a new one. */
    private function customer(array $d, ?Line $line, bool $groupByAccount = false): Customer
    {
        $u = fn (string $k) => trim((string) ($d[$k] ?? ''));
        $parent = Bridge::ten((string) ($d['parent_info']['telephone_number'] ?? ''));
        // a family member (Telgoo5 parent_info) belongs on its main line's account, also when it was copied on its own first
        $parentCustomer = $parent !== '' && $parent !== Bridge::ten($u('mdn')) ? Line::where('msisdn', $parent)->first()?->customer : null;
        $c = ($parentCustomer && $line?->managed_by === 'telgoo5' ? $parentCustomer : null)
            ?? $line?->customer
            ?? $parentCustomer
            ?? ($groupByAccount && $u('account_no') !== '' ? Customer::where('t5_account_number', $u('account_no'))->first() : null)
            ?? ($u('customer_id') !== '' ? Customer::where('t5_customer_id', $u('customer_id'))->first() : null)
            ?? Customer::where('t5_enrollment_id', strtoupper($u('enrollment_id')))->first();
        $isMember = $parent !== '' && $parent !== Bridge::ten($u('mdn'));
        // a line joining an account another line already holds (a family by Telgoo5 Account Number): the holder stays
        if ($line === null && $c !== null && $c->lines()->exists()) {
            $isMember = true;
        }
        $zip = substr(preg_replace('/\D/', '', $u('service_zip') ?: $u('zip_code')), 0, 5);
        $fields = array_filter([
            'first_name' => ucwords(strtolower($u('first_name'))), 'last_name' => ucwords(strtolower($u('last_name'))),
            'email' => strtolower($u('email_id') ?: $u('email')), 'phone' => Bridge::ten($u('alternate_mobile_no')),
            'address1' => $u('service_address_one'), 'address2' => $u('service_address_two'), 'city' => ucwords(strtolower($u('service_city'))),
            'state' => strtoupper(substr($u('service_state'), 0, 2)), 'zip' => strlen($zip) === 5 ? $zip : null,
            'dob' => self::day($u('dob')), 't5_customer_id' => $u('customer_id'), 't5_account_number' => $u('account_no'),
            'language' => match (strtoupper(substr($u('preferred_language'), 0, 2))) { 'SP', 'ES' => 'es', 'EN' => 'en', default => null },
        ], fn ($v) => $v !== null && $v !== '');
        // the family's main line names the account; a member's own row does not overwrite it
        if (! $isMember || $c === null) {
            $fields['t5_enrollment_id'] = strtoupper($u('enrollment_id')) ?: null;
        }
        $pin = preg_replace('/\D/', '', $u('pin') ?: $u('account_pin'));
        if (strlen($pin) >= 4 && strlen($pin) <= 10) {
            $fields['pin'] = $pin;   // the PIN the customer already knows (caller verification)
        }
        if ($c === null) {
            $c = Customer::create($fields + ['first_name' => 'Customer', 'last_name' => '-', 'pin' => \App\Customers\CustomerForm::generatePin(),
                'status' => 'active', 'created_by' => self::BY, 'managed_by' => 'telgoo5']);
        } elseif ($c->managed_by === 'telgoo5' && ! $isMember
            && ($c->t5_enrollment_id === null || $c->t5_enrollment_id === strtoupper($u('enrollment_id')) || $c->lines()->where('id', '!=', $line?->id ?? 0)->doesntExist())) {
            // only the line that holds the account (or its only line) updates the holder's details
            $c->update($fields);   // Telgoo5 wins (not from a family member's row)
        }
        $this->mailing($c, $d);

        return $c;
    }

    private function line(array $d, Customer $c, ?Line $line, string $by, bool $live = true): Line
    {
        $u = fn (string $k) => trim((string) ($d[$k] ?? ''));
        $status = Bridge::status($d);
        $paid = self::day($u('plan_expiry_date'));
        $zip = substr(preg_replace('/\D/', '', $u('service_zip') ?: $u('zip_code')), 0, 5);
        $esim = (array) (((array) ($d['e_sim_details'] ?? []))[strtoupper($u('enrollment_id'))] ?? []);
        $money = fn ($v) => is_numeric($v) ? (int) round((float) $v * 100) : null;
        $parent = Bridge::ten((string) ($d['parent_info']['telephone_number'] ?? ''));
        $children = array_values(array_filter(array_map(fn ($x) => Bridge::ten((string) (((array) $x)['mdn'] ?? '')), (array) ($d['child_info'] ?? []))));
        $values = array_filter([
            'customer_id' => $c->id, 'carrier_id' => $this->carrier($u('carrier'))->id, 'plan_id' => $this->plan($u('plan_code'), $u('plan_name'))->id,
            'iccid' => strlen((string) Bridge::iccid($d)) >= 18 && strlen((string) Bridge::iccid($d)) <= 22 ? Bridge::iccid($d) : null, 'imei' => self::imei($u('esn_number')),
            'make_model' => mb_substr($u('make_model'), 0, 80) ?: null,
            'zip' => strlen($zip) === 5 ? $zip : null, 'status' => $status === 'unknown' ? null : $status,
            'paid_through' => $paid ? Carbon::parse($paid)->endOfDay() : null, 'activated_at' => self::day($u('approved_date')),
            't5_enrollment_id' => strtoupper($u('enrollment_id')) ?: null,
        ], fn ($v) => $v !== null && $v !== '');
        $values['is_esim'] = $esim !== [] && (string) ($esim['is_esim'] ?? '1') !== '0';
        $values['managed_by'] = 'telgoo5';
        $values['t5_checked_at'] = $live ? now() : null;   // a file row is not a check with Telgoo5: the refresh still reads it
        $values['t5_diff'] = null;
        $values['t5_data'] = ['plan_price_cents' => $money($d['plan_total_price'] ?? null), 'grace_until' => self::day($u('plan_grace_expiry_date')),
            'next_change' => $u('next_plan_change_renew_type') !== '' ? trim($u('next_plan_change_renew_type').' '.(self::day($u('next_plan_change_renew_date')) ?? '')) : null,
            'plan_name' => $u('plan_name') ?: null, 'plan_code' => $u('plan_code') ?: null, 'line_status' => $u('line_status') ?: null,
            'account_status' => $u('status') ?: null, 'wallet_cents' => $money($d['wallet_balance'] ?? null), 'renewal_cents' => $money($d['bill_to_customer'] ?? null),
            'family' => $parent !== '' && $parent !== Bridge::ten($u('mdn')) ? ['main' => $parent] : ($children ? ['members' => $children] : null),
            // a SIM value that is not an ICCID (18 to 22 digits) is kept as Telgoo5 gave it, here only
            // Telgoo5's device field sometimes holds something other than an IMEI (14 to 16 digits): kept as given, here only
            'esn_as_given' => $u('esn_number') !== '' && self::imei($u('esn_number')) === null ? mb_substr($u('esn_number'), 0, 40) : null,
            'sim_as_given' => ($bad = Bridge::iccid($d)) !== null && (strlen($bad) < 18 || strlen($bad) > 22) ? mb_substr($u('sim'), 0, 40) : null,
            'disconnected' => self::day($u('disconnection_date')), 'disconnection_reason' => $u('disconnection_reason') ?: null,
            // the line's own holder in Telgoo5: a family member keeps its own name, contact and Telgoo5 account here,
            // since its line sits on the main line's account (owner, Dec 10 2026: shown on the family's lines)
            'holder' => self::holder($d, $live)];
        // Telgoo5's customer_info answers a family member's line with the main line holder's details (owner, Dec 10
        // 2026: Mark is the main line, Sharon and Ryan the members). The member's own holder from the download is kept.
        $isMemberLine = $parent !== '' && $parent !== Bridge::ten($u('mdn'));
        $had = (array) (((array) ($line?->t5_data ?? []))['holder'] ?? []);
        if ($live && ($had['source'] ?? null) === 'download' && ($isMemberLine || ! empty(((array) ($line?->t5_data ?? []))['family']['main']))) {
            $values['t5_data']['holder'] = $had;
        }
        // keys this copy does not set (e.g. the NetworkIP account) are kept
        $values['t5_data'] += array_diff_key((array) ($line?->t5_data ?? []), $values['t5_data']);
        // the number: a line still in service holds it; a past line keeps it only as its former number (Telgoo5 reuses
        // numbers). A past line holding the number gives it up; another line in service holding it is a conflict.
        $mdn = Bridge::ten($u('mdn'));
        $values['msisdn'] = null;
        $values['t5_data']['former_mdn'] = null;
        if ($mdn !== '' && ($values['status'] ?? $line?->status) !== 'deactivated') {
            $holder = Line::where('msisdn', $mdn)->when($line, fn ($q) => $q->where('id', '!=', $line->id))->first();
            if ($holder && ! in_array($holder->status, ['deactivated', 'failed'], true)) {
                throw new \RuntimeException('Number in use by another line in service (line '.$holder->id.'); not copied.');
            }
            if ($holder) {
                $holder->forceFill(['msisdn' => null, 't5_data' => ['former_mdn' => $mdn] + (array) $holder->t5_data])->saveQuietly();
                LineEvent::create(['line_id' => $holder->id, 'event' => 'number_released', 'summary' => 'Number '.$mdn.' now belongs to another line (Telgoo5)', 'by' => $by]);
            }
            $values['msisdn'] = $mdn;
        } elseif ($mdn !== '') {
            $values['t5_data']['former_mdn'] = $mdn;
        }
        if ($line === null) {
            $line = tap((new Line)->forceFill($values + ['iccid' => '', 'zip' => $c->zip ?: '00000', 'status' => 'activating', 'created_by' => $by]))->save();
            LineEvent::create(['line_id' => $line->id, 'event' => 'synced', 'summary' => 'Copied from Telgoo5 (run by Telgoo5)', 'by' => $by]);

            return $line;
        }
        $watch = ['status', 'paid_through', 'iccid', 'imei', 'msisdn', 'plan_id'];
        $before = array_map(fn ($k) => $line->$k instanceof Carbon ? $line->$k->toDateString() : (string) $line->$k, array_combine($watch, $watch));
        $line->forceFill($values)->save();
        $after = array_map(fn ($k) => $line->$k instanceof Carbon ? $line->$k->toDateString() : (string) $line->$k, array_combine($watch, $watch));
        if ($changed = array_keys(array_diff_assoc($after, $before))) {
            LineEvent::create(['line_id' => $line->id, 'event' => 'synced', 'summary' => 'Updated from Telgoo5: '.implode(', ', $changed),
                'detail' => ['before' => array_intersect_key($before, array_flip($changed)), 'after' => array_intersect_key($after, array_flip($changed))], 'by' => $by]);
        }

        return $line;
    }

    /** The line holder's own details from Telgoo5 (name, contact, Telgoo5 customer and account number, service address). */
    public static function holder(array $d, bool $live = true): ?array
    {
        $u = fn (string $k) => trim((string) ($d[$k] ?? ''));
        $name = trim(ucwords(strtolower($u('first_name'))).' '.ucwords(strtolower($u('last_name'))));
        $address = implode(', ', array_filter([trim($u('service_address_one').' '.$u('service_address_two')), ucwords(strtolower($u('service_city'))),
            trim(strtoupper(substr($u('service_state'), 0, 2)).' '.substr(preg_replace('/\D/', '', $u('service_zip') ?: $u('zip_code')), 0, 5))]));
        $h = array_filter(['name' => $name, 'email' => strtolower($u('email_id') ?: $u('email')), 'phone' => Bridge::ten($u('alternate_mobile_no')),
            'customer_id' => $u('customer_id'), 'account_no' => $u('account_no'), 'address' => $address], fn ($v) => $v !== '');

        return $h ? $h + ['source' => $live ? 'telgoo5' : 'download'] : null;
    }

    /** The mailing address (customer_info's mailing_*, else the download's billing address) when it differs from the service address. */
    private function mailing(Customer $c, array $d): void
    {
        $u = fn (string $k) => trim((string) ($d[$k] ?? ''));
        $p = $u('mailing_address_one') !== '' ? 'mailing' : 'billing';
        $street = $p === 'mailing' ? $u('mailing_address_one') : ($u('billing_address_one') ?: $u('billing_address1'));
        $zip = substr(preg_replace('/\D/', '', $p === 'mailing' ? $u('mailing_zip') : ($u('billing_zip_code') ?: $u('billing_zip'))), 0, 5);
        $state = strtoupper(substr($u($p.'_state'), 0, 2));
        if ($street === '' || strlen($zip) !== 5 || strlen($state) !== 2 || ($street === $c->address1 && $zip === $c->zip) || $c->managed_by !== 'telgoo5') {
            return;
        }
        $c->addresses()->updateOrCreate(['kind' => 'mailing'], ['address1' => $street, 'address2' => $u($p.'_address_two') ?: null,
            'city' => ucwords(strtolower($u($p.'_city'))) ?: '-', 'state' => $state, 'zip' => $zip]);
    }

    /** Account status from its lines: closed once every line is gone; the EM account number for every copied account. */
    private function settle(Customer $c): void
    {
        $live = $c->lines()->whereNotIn('status', ['deactivated', 'failed'])->exists();
        if ($c->managed_by === 'telgoo5') {
            $c->update(['status' => $live ? 'active' : 'closed']);
        }
        if ($c->fresh()->account_number === null) {
            $c->forceFill(['account_number' => Customer::numberFor($c->id)])->saveQuietly();
        }
    }

    /** Telgoo5's carrier code → the BSS carrier (config services.telgoo5.carriers; T-Mobile codes start with TMB). */
    private function carrier(string $t5): Carrier
    {
        $t5 = strtoupper($t5);
        foreach ((array) config('services.telgoo5.carriers', []) as $code => $c) {
            $theirs = strtoupper((string) ($c['code'] ?? ''));
            if ($theirs !== '' && ($t5 === $theirs || str_starts_with($t5, $theirs))) {
                if ($found = Carrier::where('code', $code)->first()) {
                    return $found;
                }
            }
        }

        // the download's friendly names ("Tmobile PWG", "Blue Connects ATT")
        $plain = preg_replace('/[^A-Z]/', '', $t5);
        $code = match (true) {
            str_contains($plain, 'BLUE') || str_contains($plain, 'ATT') => 'bc',
            str_contains($plain, 'TMOBILE') || str_starts_with($plain, 'TMB') || str_contains($plain, 'PWG') => 'pwg',
            default => 'pwg',
        };

        return Carrier::where('code', $code)->first() ?? Carrier::where('code', 'pwg')->first() ?? Carrier::firstOrFail();
    }

    /** The BSS plan with this Telgoo5 plan code; a plan Telgoo5 has that the BSS does not sell goes on the "Telgoo5 plan" placeholder. */
    private function plan(string $code, string $name): Plan
    {
        if ($code !== '' && ($p = Plan::where('kind', 'plan')->where('t5_plan_code', $code)->orderByRaw("status = 'active' desc")->first())) {
            return $p;
        }

        return Plan::firstOrCreate(['code' => 'T5-OTHER'], ['kind' => 'plan', 'internal_name' => 'Telgoo5 plan not in the BSS (placeholder for copied lines)',
            'name' => 'Telgoo5 plan', 'plan_type' => 'other', 'networks' => [], 'channels' => [], 'status' => 'retired', 'service_type' => 'prepaid',
            'account_type' => 'single']);
    }

    /** An IMEI is 14 to 16 digits; anything else is not one. */
    private static function imei(string $v): ?string
    {
        $d = preg_replace('/\D/', '', $v);

        return strlen($d) >= 14 && strlen($d) <= 16 ? $d : null;
    }

    private static function day(?string $v): ?string
    {
        $v = trim((string) $v);
        if ($v === '' || str_starts_with($v, '0000')) {
            return null;
        }
        try {
            return Carbon::parse($v)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
