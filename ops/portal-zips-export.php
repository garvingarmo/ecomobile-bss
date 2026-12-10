<?php
// Read-only (Dec 10 2026): the dealer portal's ZIP list (its `zipcode` table) as a CSV for the BSS service area.
// Runs with the PORTAL's loader ($B, as portaladmin, from the portal folder); writes the CSV to standard output and a
// summary to standard error. Changes nothing. The BSS then loads it: php artisan zips:import <file> (dry run first).
// Columns: zip, state, city, county, active (active = 0 when the portal marks the ZIP decommissioned).
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

if (!Schema::hasTable('zipcode')) {
    fwrite(STDERR, "No zipcode table in " . DB::getDatabaseName() . ".\n");
    exit(1);
}
$cols = Schema::getColumnListing('zipcode');
$pick = fn (array $names) => current(array_values(array_intersect($names, $cols))) ?: null;
$zipCol = $pick(['zip', 'zipcode', 'zip_code']);
$stateCol = $pick(['state', 'state_code', 'st']);
$cityCol = $pick(['city', 'primary_city', 'city_name']);
$countyCol = $pick(['county', 'county_name']);
$offCol = $pick(['decommissioned']);
if (!$zipCol || !$stateCol) {
    fwrite(STDERR, 'zipcode has no zip / state column. Columns: ' . implode(', ', $cols) . "\n");
    exit(1);
}
$out = fopen('php://stdout', 'w');
fputcsv($out, ['zip', 'state', 'city', 'county', 'active']);
$n = 0;
$off = 0;
$bad = 0;
$states = [];
$seen = [];
DB::table('zipcode')->orderBy($zipCol)->chunk(5000, function ($rows) use ($out, $zipCol, $stateCol, $cityCol, $countyCol, $offCol, &$n, &$off, &$bad, &$states, &$seen) {
    foreach ($rows as $r) {
        $r = (array) $r;
        $digits = preg_replace('/\D/', '', (string) $r[$zipCol]);
        $zip = strlen($digits) >= 3 && strlen($digits) <= 5 ? str_pad($digits, 5, '0', STR_PAD_LEFT) : '';
        $state = strtoupper(trim((string) $r[$stateCol]));
        if ($zip === '' || !preg_match('/^[A-Z]{2}$/', $state) || isset($seen[$zip])) {
            $bad++;
            continue;
        }
        $seen[$zip] = true;
        $active = $offCol && (int) ($r[$offCol] ?? 0) === 1 ? 0 : 1;
        $off += 1 - $active;
        $states[$state] = true;
        fputcsv($out, [$zip, $state, $cityCol ? trim((string) $r[$cityCol]) : '', $countyCol ? trim((string) $r[$countyCol]) : '', $active]);
        $n++;
    }
});
ksort($states);
fwrite(STDERR, "From " . DB::getDatabaseName() . ".zipcode: {$n} ZIPs written ({$off} decommissioned, written as inactive), "
    . count($states) . " states (" . implode(' ', array_keys($states)) . "). Skipped (not a ZIP / state, or repeated): {$bad}.\n");
