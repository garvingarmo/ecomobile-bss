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
    protected $signature = 'telgoo5:load-customers {dir : folder holding the CSV files} {--apply : load them (otherwise a dry run)} {--refresh : also update lines already in the BSS} {--examples= : show up to 10 examples (no personal details) of: no-number, in-service-shared-number, unknown-status, shared-account}'
        .' {--skip-never-activated : leave out past applications that never got a number or SIM}'
        .' {--group-by-account : lines sharing a Telgoo5 Account Number go on one BSS account (families)}'
        .' {--holders : only write each line\'s own holder (name, contact, Telgoo5 account) from the files onto lines already in the BSS; nothing else changes}';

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

    /**
     * Each line's own holder from the files (owner, Dec 10 2026): Telgoo5's customer_info gives a family member's line
     * the main line holder's details, so the member's own name, contact and Telgoo5 account come from the download.
     */
    private function holders(array $rows, bool $apply): int
    {
        $n = ['written' => 0, 'same' => 0, 'not_in_bss' => 0, 'no_details' => 0, 'members' => 0];
        foreach ($rows as $r) {
            $d = $this->customerInfo($r);
            $e = strtoupper((string) ($d['enrollment_id'] ?? ''));
            $line = $e !== '' ? Line::where('t5_enrollment_id', $e)->first() : null;
            if ($line === null) {
                $n['not_in_bss']++;

                continue;
            }
            $h = Mirror::holder($d, false);
            if ($h === null) {
                $n['no_details']++;

                continue;
            }
            $t5 = (array) ($line->t5_data ?? []);
            if (array_diff_key((array) ($t5['holder'] ?? []), ['source' => 1]) == array_diff_key($h, ['source' => 1]) && ($t5['holder']['source'] ?? '') === 'download') {
                $n['same']++;

                continue;
            }
            $n['written']++;
            $n['members'] += (int) (! empty($t5['family']['main']) || $this->isMember($r));
            if ($apply) {
                $line->forceFill(['t5_data' => ['holder' => $h] + $t5])->saveQuietly();
            }
        }
        $verb = $apply ? 'written' : 'would be written';
        $this->info("Line holders {$verb}: {$n['written']} (of them on family member lines: {$n['members']}). Already the same: {$n['same']}."
            ." Not in the BSS: {$n['not_in_bss']}. No name or contact in the files: {$n['no_details']}.");

        return self::SUCCESS;
    }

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
        ini_set('memory_limit', '1024M');   // tens of thousands of lines are held to join the files
        $apply = (bool) $this->option('apply');
        $this->line(($apply ? 'LOADING' : 'DRY RUN (nothing is saved; add --apply to load)').': '.count($files).' file(s).');

        // newest file first: when lists disagree, the most recently saved one wins (the others only fill what it lacks)
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        $noKey = 0;
        $byFile = [];
        foreach ($files as $f) {
            $r = $this->read($f, $noKey);
            $byFile[basename($f)] = $r['rows'];
            $this->line('  '.basename($f).": {$r['n']} rows, ".count($r['rows']).' lines ('.date('Y-m-d H:i', filemtime($f)).')');
            $this->line('    used: '.($r['used'] ? implode(', ', $r['used']) : 'none'));
            if ($r['ignored']) {
                $this->line('    ignored: '.implode(', ', $r['ignored']));
            }
            if ($r['never']) {
                $this->line('    never read: '.implode(', ', $r['never']));
            }
        }
        $rows = [];
        foreach ($byFile as $fileRows) {
            foreach ($fileRows as $key => $row) {
                $rows[$key] = ($rows[$key] ?? []) + $row;   // a later (older) file only fills empty values
            }
        }
        $this->line('Lines found: '.count($rows).($noKey ? " ({$noKey} rows without an enrollment ID or phone number skipped)" : '').'.');
        if (count($byFile) > 1) {
            $this->compare($byFile);
        }

        // main lines first, so a family member finds its main line's account
        uasort($rows, fn ($a, $b) => (int) $this->isMember($a) <=> (int) $this->isMember($b));

        $count = ['new' => 0, 'existing' => 0, 'refreshed' => 0, 'failed' => 0];
        if ($this->option('skip-never-activated')) {
            $before = count($rows);
            $rows = array_filter($rows, fn ($r) => ! $this->neverActivated($r));
            $this->line('Left out (never activated: no number, no SIM, not in service): '.($before - count($rows)).'.');
        }
        $this->profile($rows);
        if ($this->option('examples')) {
            $this->examples($rows, (string) $this->option('examples'));

            return self::SUCCESS;
        }
        if ($this->option('holders')) {
            return $this->holders($rows, $apply);
        }
        $status = [];
        $members = 0;
        $done = 0;
        $total = count($rows);
        foreach ($rows as $r) {
            if ($apply && ++$done % 5000 === 0) {
                $this->line("  … {$done} of {$total} (".date('H:i:s').')');
            }
            $d = $this->customerInfo($r);
            $st = Bridge::status($d);
            $status[$st] = ($status[$st] ?? 0) + 1;
            $members += (int) $this->isMember($r);
            $mdn = Bridge::ten((string) ($d['mdn'] ?? ''));
            $e = strtoupper((string) ($d['enrollment_id'] ?? ''));
            $exists = $e !== '' ? Line::where('t5_enrollment_id', $e)->exists() : ($mdn !== '' && Line::where('msisdn', $mdn)->exists());
            if ($exists && ! $this->option('refresh')) {
                $count['existing']++;

                continue;
            }
            if (! $apply) {
                $count[$exists ? 'refreshed' : 'new']++;

                continue;
            }
            try {
                $mirror->sync($d, 'telgoo5 customer file', (bool) $this->option('group-by-account'), false);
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

    /**
     * One file: its lines keyed by enrollment ID (else phone number), the columns it used, ignored and never read.
     *
     * @return array{rows: array<string, array>, n: int, used: list<string>, ignored: list<string>, never: list<string>}
     */
    private function read(string $file, int &$noKey): array
    {
        // Telgoo5's downloads vary: UTF-8 or UTF-16 ("Unicode text"), comma or tab, \r\n, \n or \r line ends, stray quote
        // marks inside values. Lines are read one at a time (at most 1 MB each), so a broken quote can never swallow the file.
        $peek = (string) file_get_contents($file, false, null, 0, 65536);
        $utf16 = str_starts_with($peek, "\xFF\xFE") || str_starts_with($peek, "\xFE\xFF");
        $h = fopen($file, 'r');
        if ($utf16) {
            stream_filter_append($h, 'convert.iconv.'.(str_starts_with($peek, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE').'/UTF-8', STREAM_FILTER_READ);
            $peek = (string) @iconv(str_starts_with($peek, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE', 'UTF-8//IGNORE', $peek);
        }
        $eol = str_contains($peek, "\r\n") ? "\r\n" : (str_contains($peek, "\n") ? "\n" : "\r");
        $next = function () use ($h, $eol): ?string {
            $l = stream_get_line($h, 1048576, $eol);

            return $l === false ? null : $l;
        };
        $first = preg_replace('/^(\xEF\xBB\xBF|\xFF\xFE|\xFE\xFF)/', '', (string) $next());
        $delim = collect([',', "\t", ';', '|'])->sortByDesc(fn ($c) => substr_count($first, $c))->first();
        // tab files carry no quoting: a " inside a value is just a character there
        $split = $delim === "\t"
            ? fn (string $l) => array_map(fn ($x) => trim($x, " \""), explode("\t", $l))
            : fn (string $l) => str_getcsv($l, $delim);
        $header = $split($first);
        $this->line('    read as: '.($utf16 ? 'UTF-16' : 'UTF-8').', '.['"\t"' => 'tab', '","' => 'comma', '";"' => 'semicolon', '"|"' => 'bar'][json_encode($delim)]
            .' separated, '.['"\r\n"' => 'Windows', '"\n"' => 'Unix', '"\r"' => 'old Mac'][json_encode($eol)].' line ends, '.count($header).' columns');
        $cols = $used = $ignored = $never = [];
        foreach ($header as $i => $name) {
            $name = trim((string) $name);
            $k = strtolower(preg_replace('/[^A-Za-z0-9]/', '', $name));
            if (in_array($k, self::NEVER, true)) {
                $never[] = $name;   // SSN and passwords: never read
            } elseif (isset(self::MAP[$k])) {
                $cols[$i] = self::MAP[$k];
                $used[] = $name;
            } elseif ($name !== '' && $name !== '#') {
                $ignored[] = $name;
            }
        }
        $rows = [];
        $n = 0;
        while (($l = $next()) !== null) {
            if (trim($l) === '') {
                continue;
            }
            $v = $split($l);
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
            $rows[$key] = ($rows[$key] ?? []) + $row;
        }
        fclose($h);

        return ['rows' => $rows, 'n' => $n, 'used' => array_values(array_unique($used)), 'ignored' => array_values(array_unique($ignored)), 'never' => $never];
    }

    /** What the joined lines hold (counts only): status as Telgoo5 writes it, how full each column is, family and numbers. */
    private function profile(array $rows): void
    {
        $raw = collect($rows)->countBy(fn ($r) => trim((string) ($r['status'] ?? '')) ?: '(empty)')->sortDesc();
        $this->line('Subscriber status as written: '.$raw->map(fn ($n, $s) => "{$s} {$n}")->implode(', ').'.');
        $fill = [];
        foreach ($rows as $r) {
            foreach ($r as $k => $v) {
                $fill[$k] = ($fill[$k] ?? 0) + 1;
            }
        }
        arsort($fill);
        $this->line('Lines with a value, by field: '.collect($fill)->map(fn ($n, $k) => "{$k} {$n}")->implode(', ').'.');
        $main = ['same as the line' => 0, 'another number (family)' => 0, 'empty' => 0];
        $live = $all = [];
        foreach ($rows as $r) {
            $m = Bridge::ten((string) ($r['mdn'] ?? ''));
            $p = Bridge::ten((string) ($r['main_mdn'] ?? ''));
            $main[$p === '' ? 'empty' : ($p === $m ? 'same as the line' : 'another number (family)')]++;
            if ($m !== '') {
                $all[$m] = ($all[$m] ?? 0) + 1;
                if (Bridge::status($this->customerInfo($r)) !== 'deactivated') {
                    $live[$m] = ($live[$m] ?? 0) + 1;
                }
            }
        }
        $this->line('Main MDN: '.collect($main)->map(fn ($n, $k) => "{$k} {$n}")->implode(', ').'.');
        $noNumber = count($rows) - array_sum($all);
        $reused = count(array_filter($all, fn ($n) => $n > 1));
        $clash = count(array_filter($live, fn ($n) => $n > 1));
        // how lines group into accounts: Telgoo5's account number and customer ID, shared by several lines or not
        foreach (['account_no' => 'Account Number', 'customer_id' => 'Customer ID'] as $k => $label) {
            $all2 = $live2 = [];
            foreach ($rows as $r) {
                $v = trim((string) ($r[$k] ?? ''));
                if ($v === '') {
                    continue;
                }
                $all2[$v] = ($all2[$v] ?? 0) + 1;
                if (Bridge::status($this->customerInfo($r)) !== 'deactivated') {
                    $live2[$v] = ($live2[$v] ?? 0) + 1;
                }
            }
            $shared = array_filter($all2, fn ($n) => $n > 1);
            $sharedLive = array_filter($live2, fn ($n) => $n > 1);
            $this->line("{$label}: ".count($all2).' different; shared by several lines: '.count($shared).' (covering '.array_sum($shared).' lines, the most on one: '.($shared ? max($shared) : 0).')'
                .'; shared by several lines in service: '.count($sharedLive).' (covering '.array_sum($sharedLive).' lines).');
        }
        $this->line("Numbers: lines without one {$noNumber}; numbers on more than one line {$reused} (Telgoo5 reuses numbers: past lines keep theirs as their former number)"
            .($clash ? "; numbers on more than one line IN SERVICE {$clash} (only the first is loaded with it; the others are listed as failed)" : '').'.');
    }

    /** Up to 10 lines of a kind, without personal details (no name, address, email, date of birth or full numbers). */
    private function examples(array $rows, string $kind): void
    {
        $live = [];
        foreach ($rows as $r) {
            $m = Bridge::ten((string) ($r['mdn'] ?? ''));
            if ($m !== '' && Bridge::status($this->customerInfo($r)) !== 'deactivated') {
                $live[$m] = ($live[$m] ?? 0) + 1;
            }
        }
        $pick = collect($rows)->filter(fn ($r) => match ($kind) {
            'no-number' => Bridge::ten((string) ($r['mdn'] ?? '')) === '',
            'in-service-shared-number' => ($live[Bridge::ten((string) ($r['mdn'] ?? ''))] ?? 0) > 1,
            'unknown-status' => Bridge::status($this->customerInfo($r)) === 'unknown',
            'shared-account' => false,
            default => false,
        });
        if ($kind === 'shared-account') {
            $groups = collect($rows)->filter(fn ($r) => trim((string) ($r['account_no'] ?? '')) !== '')->groupBy(fn ($r) => trim((string) $r['account_no']))
                ->filter(fn ($g) => $g->count() > 1)->sortByDesc(fn ($g) => $g->count());
            $this->line("Telgoo5 Account Numbers shared by several lines: {$groups->count()}:");
            $this->table(['Account Number', 'Lines', 'In service', 'Statuses', 'Enrollments', 'Numbers (last 4)'], $groups->map(fn ($g, $acct) => [$acct, $g->count(),
                $g->filter(fn ($r) => Bridge::status($this->customerInfo($r)) !== 'deactivated')->count(),
                $g->countBy(fn ($r) => $r['status'] ?? '?')->map(fn ($n, $s) => "{$s} {$n}")->implode(', '),
                mb_strimwidth($g->pluck('enrollment_id')->implode(' '), 0, 60, '…'),
                mb_strimwidth($g->map(fn ($r) => ($m = Bridge::ten((string) ($r['mdn'] ?? ''))) !== '' ? '…'.substr($m, -4) : '-')->implode(' '), 0, 50, '…')])->values()->all());

            return;
        }
        $this->line("Examples of {$kind}: {$pick->count()} lines; the first 10 (no personal details):");
        $this->table(['Enrollment', 'Status as written', 'App. activation', 'Activation', 'Created', 'Disconnection', 'Plan', 'Carrier', 'SIM', 'Number'],
            $pick->take(10)->map(fn ($r) => [$r['enrollment_id'] ?? '', $r['status'] ?? '', $r['approved_date2'] ?? '', $r['approved_date'] ?? '', $r['approved_date3'] ?? '',
                $r['disconnection_date'] ?? '', mb_substr((string) ($r['plan_name'] ?? ''), 0, 40), $r['carrier'] ?? '',
                isset($r['sim']) ? '…'.substr((string) $r['sim'], -4) : '', ($m = Bridge::ten((string) ($r['mdn'] ?? ''))) !== '' ? '…'.substr($m, -4) : ''])->values()->all());
    }

    /** How the lists overlap, and per field how many lines differ between them (counts only, no values). */
    private function compare(array $byFile): void
    {
        $in = [];
        foreach ($byFile as $file => $fileRows) {
            foreach (array_keys($fileRows) as $key) {
                $in[$key][] = $file;
            }
        }
        $spread = collect($in)->countBy(fn ($files) => count($files))->sortKeys();
        $this->line('In how many lists each line appears: '.$spread->map(fn ($n, $k) => "{$k} list".($k > 1 ? 's' : '').": {$n}")->implode(', ').'.');
        foreach ($byFile as $file => $fileRows) {
            $only = collect(array_keys($fileRows))->filter(fn ($k) => count($in[$k]) === 1)->count();
            $this->line("  {$file}: {$only} lines only in this list");
        }
        $diff = [];
        foreach ($in as $key => $files) {
            if (count($files) < 2) {
                continue;
            }
            $seen = [];
            foreach ($files as $file) {
                foreach ($byFile[$file][$key] as $field => $val) {
                    $seen[$field][] = $this->norm($field, $val);
                }
            }
            foreach ($seen as $field => $vals) {
                if (count(array_unique(array_filter($vals, fn ($x) => $x !== ''))) > 1) {
                    $diff[$field] = ($diff[$field] ?? 0) + 1;
                }
            }
        }
        arsort($diff);
        $this->line($diff ? 'Lines whose lists disagree, by field (the newest list wins): '.collect($diff)->map(fn ($n, $f) => "{$f} {$n}")->implode(', ').'.'
            : 'Where the lists overlap, they agree.');
    }

    private function norm(string $field, string $v): string
    {
        return match (true) {
            in_array($field, self::DATES, true) => (string) self::date($v),
            in_array($field, ['mdn', 'main_mdn', 'alternate_mobile_no'], true) => Bridge::ten($v),
            default => strtolower(preg_replace('/[^A-Za-z0-9]/', '', $v)),
        };
    }

    /** A past application that never became a line: no number, no SIM, and not in service. */
    private function neverActivated(array $r): bool
    {
        return Bridge::ten((string) ($r['mdn'] ?? '')) === '' && trim((string) ($r['sim'] ?? '')) === ''
            && Bridge::status($this->customerInfo($r)) === 'deactivated';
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
        // a line Telgoo5 lists as in service keeps an old disconnection date after a reconnection: its status wins
        $inService = in_array(strtolower(trim((string) ($r['status'] ?? ''))), ['active', 'suspend', 'suspended', 'dispatched'], true);
        if (! empty($r['disconnection_date']) && ! $inService) {
            $r['is_disconnected'] = 'Y';
        } elseif ($inService) {
            unset($r['disconnection_date']);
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
