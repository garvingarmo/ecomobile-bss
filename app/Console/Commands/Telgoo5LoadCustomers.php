<?php

namespace App\Console\Commands;

use App\Models\Line;
use App\Telgoo5\Bridge;
use App\Telgoo5\Mirror;
use Illuminate\Console\Command;

/**
 * Load every Telgoo5 customer, current and past, from Telgoo5's customer download (CSV files; owner, Dec 9 2026) into
 * the BSS as copies flagged "run by Telgoo5" (App\Telgoo5\Mirror): one profile for every customer.
 *
 * - Every *.csv in the folder is read. Several files may hold the same lines with more or fewer columns: rows are joined
 *   on the enrollment ID (else the phone number), and a value in one file fills what another left empty.
 * - The SSN column is dropped when the header is read: it is never kept, shown or loaded.
 * - Dry run unless --apply. Output is counts only (no names, numbers or addresses).
 * - Lines already in the BSS are left alone (Telgoo5 refreshes them when their profile opens) unless --refresh.
 */
class Telgoo5LoadCustomers extends Command
{
    protected $signature = 'telgoo5:load-customers {dir : folder holding the CSV files} {--apply : load them (otherwise a dry run)} {--refresh : also update lines already in the BSS}';

    protected $description = 'Load Telgoo5 customers (current and past) from its CSV download, flagged as run by Telgoo5';

    /** Column (letters and digits only, lower case) → the customer_info field Mirror reads. First column wins, a repeat fills gaps. */
    private const MAP = [
        'enrollmentid' => 'enrollment_id', 'accountnumber' => 'account_no', 'customerid' => 'customer_id',
        'cellularphone' => 'mdn', 'mdn' => 'mdn', 'phonenumber' => 'mdn', 'telephonenumber' => 'mdn', 'mainmdn' => 'main_mdn',
        'subscriberstatus' => 'status', 'status' => 'status', 'accountstatus' => 'status',
        'firstname' => 'first_name', 'lastname' => 'last_name',
        'emailaddress' => 'email_id', 'email' => 'email_id', 'emailid' => 'email_id',
        'dateofbirth' => 'dob', 'dob' => 'dob', 'contactphone' => 'alternate_mobile_no', 'alternatephone' => 'alternate_mobile_no',
        'address1' => 'service_address_one', 'address2' => 'service_address_two', 'city' => 'service_city', 'state' => 'service_state',
        'zip' => 'service_zip', 'zipcode' => 'service_zip',
        'billingaddress1' => 'billing_address_one', 'billingaddress2' => 'billing_address_two', 'billingcity' => 'billing_city',
        'billingstate' => 'billing_state', 'billingzipcode' => 'billing_zip_code', 'billingzip' => 'billing_zip_code',
        'activationdate' => 'approved_date', 'applicationactivationdate' => 'approved_date2', 'datecreated' => 'approved_date3',
        'disconnectiondate' => 'disconnection_date', 'disconnectdate' => 'disconnection_date', 'disconnectionreason' => 'disconnection_reason',
        'sim' => 'sim', 'iccid' => 'sim', 'simesn' => 'sim', 'esn' => 'sim', 'imei' => 'esn_number', 'deviceid' => 'esn_number',
        'currentplanname' => 'plan_name', 'planname' => 'plan_name', 'plan' => 'plan_name', 'plancode' => 'plan_code',
        'planexpirydate' => 'plan_expiry_date', 'planexpirationdate' => 'plan_expiry_date', 'expirydate' => 'plan_expiry_date',
        'walletbalance' => 'wallet_balance', 'carrier' => 'carrier', 'pin' => 'pin', 'accountpin' => 'pin',
    ];

    private const DATES = ['dob', 'approved_date', 'approved_date2', 'approved_date3', 'disconnection_date', 'plan_expiry_date'];

    /** Never read, whatever the file calls them. */
    private const NEVER = ['ssn', 'socialsecuritynumber', 'ssnlast4', 'ssnlastfour', 'password', 'accountpassword'];

    public function handle(Mirror $mirror): int
    {
        $dir = rtrim((string) $this->argument('dir'), '/');
        $files = glob($dir.'/*.csv') ?: [];
        if ($files === []) {
            $this->error('No .csv files in '.$dir.'.');

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');
        $this->line(($apply ? 'LOADING' : 'DRY RUN (nothing is saved; add --apply to load)').': '.count($files).' file(s).');

        $rows = [];
        $noKey = 0;
        foreach ($files as $f) {
            [$n, $kept] = $this->read($f, $rows, $noKey);
            $this->line('  '.basename($f).": {$n} rows, {$kept} columns used");
        }
        $this->line('Lines found: '.count($rows).($noKey ? " ({$noKey} rows without an enrollment ID or phone number skipped)" : '').'.');

        // main lines first, so a family member finds its main line's account
        uasort($rows, fn ($a, $b) => (int) $this->isMember($a) <=> (int) $this->isMember($b));

        $count = ['new' => 0, 'existing' => 0, 'refreshed' => 0, 'failed' => 0];
        $status = [];
        $members = 0;
        foreach ($rows as $r) {
            $d = $this->customerInfo($r);
            $st = Bridge::status($d);
            $status[$st] = ($status[$st] ?? 0) + 1;
            $members += (int) $this->isMember($r);
            $mdn = Bridge::ten((string) ($d['mdn'] ?? ''));
            $exists = Line::where('t5_enrollment_id', strtoupper((string) ($d['enrollment_id'] ?? '')) ?: '-')->orWhere('msisdn', $mdn ?: '-')->exists();
            if ($exists && ! $this->option('refresh')) {
                $count['existing']++;

                continue;
            }
            if (! $apply) {
                $count[$exists ? 'refreshed' : 'new']++;

                continue;
            }
            try {
                $mirror->sync($d, 'telgoo5 customer file');
                $count[$exists ? 'refreshed' : 'new']++;
            } catch (\Throwable $e) {
                $count['failed']++;
                if ($count['failed'] <= 10) {
                    $this->warn('  not loaded (enrollment '.($d['enrollment_id'] ?? '?').'): '.mb_substr($e->getMessage(), 0, 160));
                }
            }
        }
        ksort($status);
        $this->line('By status: '.collect($status)->map(fn ($n, $s) => "{$s} {$n}")->implode(', ').". Family member lines: {$members}.");
        $verb = $apply ? '' : 'would be ';
        $this->info("New lines {$verb}loaded: {$count['new']}. Already in the BSS: {$count['existing']}".($this->option('refresh') ? ", {$verb}refreshed: {$count['refreshed']}" : ' (left alone; add --refresh to update them)').'.'
            .($count['failed'] ? " Failed: {$count['failed']}." : ''));

        return $count['failed'] ? self::FAILURE : self::SUCCESS;
    }

    /** Reads one file into $rows (joined by enrollment ID, else phone number). @return array{0: int, 1: int} rows, columns used */
    private function read(string $file, array &$rows, int &$noKey): array
    {
        $h = fopen($file, 'r');
        $first = (string) fgets($h);
        $first = preg_replace('/^\xEF\xBB\xBF/', '', $first);
        $delim = collect([',', "\t", ';', '|'])->sortByDesc(fn ($c) => substr_count($first, $c))->first();
        $header = str_getcsv(rtrim($first, "\r\n"), $delim);
        $cols = [];
        foreach ($header as $i => $name) {
            $k = strtolower(preg_replace('/[^A-Za-z0-9]/', '', (string) $name));
            if (in_array($k, self::NEVER, true) || ! isset(self::MAP[$k])) {
                continue;   // SSN and passwords: never read
            }
            $cols[$i] = self::MAP[$k];
        }
        $n = 0;
        while (($v = fgetcsv($h, 0, $delim)) !== false) {
            if ($v === [null] || $v === []) {
                continue;
            }
            $n++;
            $row = [];
            foreach ($cols as $i => $field) {
                $val = trim((string) ($v[$i] ?? ''));
                if ($val !== '' && ($row[$field] ?? '') === '') {   // first column with a value wins
                    $row[$field] = $val;
                }
            }
            $e = strtoupper($row['enrollment_id'] ?? '');
            $m = Bridge::ten((string) ($row['mdn'] ?? ''));
            $key = $e !== '' ? 'E:'.$e : ($m !== '' ? 'M:'.$m : null);
            if ($key === null) {
                $noKey++;

                continue;
            }
            // the same line in another file: its values fill only what is still empty
            $rows[$key] = ($rows[$key] ?? []) + $row;
        }
        fclose($h);

        return [$n, count($cols)];
    }

    private function isMember(array $r): bool
    {
        $main = Bridge::ten((string) ($r['main_mdn'] ?? ''));

        return $main !== '' && $main !== Bridge::ten((string) ($r['mdn'] ?? ''));
    }

    /** One file row in customer_info's shape, for App\Telgoo5\Mirror. */
    private function customerInfo(array $r): array
    {
        foreach (self::DATES as $k) {
            if (isset($r[$k])) {
                $r[$k] = self::date($r[$k]);
            }
        }
        $r['approved_date'] = $r['approved_date'] ?? $r['approved_date2'] ?? $r['approved_date3'] ?? null;
        if ($this->isMember($r)) {
            $r['parent_info'] = ['telephone_number' => Bridge::ten((string) $r['main_mdn'])];
        }
        if (! empty($r['disconnection_date'])) {
            $r['is_disconnected'] = 'Y';
        }
        unset($r['main_mdn'], $r['approved_date2'], $r['approved_date3']);

        return array_filter($r, fn ($v) => $v !== null && $v !== '');
    }

    /** MM/DD/YYYY, MM-DD-YYYY (Telgoo5's screens) or YYYY-MM-DD; time ignored. */
    private static function date(string $v): ?string
    {
        $v = trim($v);
        if ($v === '' || str_starts_with($v, '0000')) {
            return null;
        }
        if (preg_match('#^(\d{1,2})[/-](\d{1,2})[/-](\d{4})#', $v, $m)) {
            return checkdate((int) $m[1], (int) $m[2], (int) $m[3]) ? sprintf('%04d-%02d-%02d', $m[3], $m[1], $m[2]) : null;
        }
        if (preg_match('#^(\d{4})-(\d{2})-(\d{2})#', $v, $m)) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? "{$m[1]}-{$m[2]}-{$m[3]}" : null;
        }

        return null;
    }
}
