<?php

namespace App\Inventory;

use App\Models\Sim;
use App\Models\SimBatch;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use SplFileObject;

/**
 * Reads an aggregator's SIM or eSIM file (CSV with a header row) and adds the SIMs to inventory.
 *
 * Read: the ICCID, the SKU and IMSI, the SIM codes PIN1 / PUK1 / PIN2 / PUK2 (stored encrypted: owner, Dec 3 2026, the team
 * must be able to get them when needed), and for eSIM the activation code (or SM-DP+ address + matching ID).
 * Network authentication keys (Ki, OPc) and every other column are ignored and never stored. Comma, tab, semicolon or pipe separated:
 * the separator is detected from the header line. check() reports what would happen; import() does it.
 */
class SimImporter
{
    private const ICCID_HEADERS = ['iccid', 'sim', 'simnumber', 'iccidnumber', 'serial'];
    private const CODE_HEADERS = ['activationcode', 'lpa', 'qrcode', 'qr', 'lpastring'];
    private const SMDP_HEADERS = ['smdp', 'smdpaddress', 'smdpplusaddress'];
    private const MATCHING_HEADERS = ['matchingid', 'matching', 'acmatchingid'];
    private const SKU_HEADERS = ['sku', 'productcode', 'itemcode', 'partnumber'];
    private const IMSI_HEADERS = ['imsi'];
    private const CODE_COLUMNS = ['pin1' => ['pin1', 'pin'], 'puk1' => ['puk1', 'puk'], 'pin2' => ['pin2'], 'puk2' => ['puk2']];
    private const DELIMITERS = ["\t", ',', ';', '|'];

    /**
     * @param  array<string, string|null>  $columns  iccid, code, smdp, matching, sku, imsi: header names to use instead of guessing
     */
    public function check(string $path, string $supplier, string $type, array $columns = []): ImportReport
    {
        $this->validateTarget($supplier, $type);
        [$header, $rows] = $this->read($path);
        $map = $this->map($header, $type, $columns);

        $report = new ImportReport($map);
        $seen = [];

        foreach ($rows as $line => $row) {
            $report->rowsInFile++;
            $iccid = Iccid::clean((string) ($row[$map['iccid']] ?? ''));
            if ($iccid === null) {
                $report->invalid[] = $line;

                continue;
            }

            $code = null;
            if ($type === 'esim') {
                $code = $this->activationCode($row, $map);
                if ($code === null) {
                    $report->missingCode[] = $line;

                    continue;
                }
            }

            $key = substr($iccid, 0, 19); // with or without check digit counts as the same SIM
            if (isset($seen[$key])) {
                $report->duplicateInFile[] = $line;

                continue;
            }
            $seen[$key] = true;
            $report->toAdd[$iccid] = [
                'code' => $code,
                'sku' => $this->cell($row, $map['sku'], 60),
                'imsi' => $this->cell($row, $map['imsi'], 15),
                'pin1' => $this->cell($row, $map['pin1'], 16),
                'puk1' => $this->cell($row, $map['puk1'], 16),
                'pin2' => $this->cell($row, $map['pin2'], 16),
                'puk2' => $this->cell($row, $map['puk2'], 16),
            ];
        }

        // Already in inventory (any supplier), in any of the ICCID's forms.
        // Note: PHP turns numeric-string array keys (19-digit ICCIDs) into integers, so every key is cast back to
        // string before it is used as an ICCID.
        foreach (array_chunk(array_map('strval', array_keys($report->toAdd)), 500) as $chunk) {
            $forms = [];
            foreach ($chunk as $iccid) {
                foreach (Iccid::candidates($iccid) as $f) {
                    $forms[$f] = $iccid;
                }
            }
            foreach (Sim::whereIn('iccid', array_map('strval', array_keys($forms)))->pluck('iccid') as $existing) {
                $original = (string) $forms[$existing];
                $report->alreadyInInventory[] = $original;
                unset($report->toAdd[$original]);
            }
        }

        return $report;
    }

    /** @param  array<string, string|null>  $columns */
    public function import(string $path, string $supplier, string $type, string $reference, string $by, array $columns = []): ImportReport
    {
        $report = $this->check($path, $supplier, $type, $columns);
        $network = (string) config("suppliers.{$supplier}.network");

        DB::transaction(function () use ($report, $supplier, $network, $type, $reference, $by, $path) {
            $batch = SimBatch::create([
                'supplier' => $supplier, 'network' => $network, 'type' => $type, 'reference' => $reference,
                'file_name' => basename($path), 'rows_in_file' => $report->rowsInFile,
                'rows_added' => count($report->toAdd), 'rows_skipped' => $report->rowsInFile - count($report->toAdd),
                'imported_by' => $by,
            ]);
            $report->batchId = $batch->id;

            // In chunks; the activation code is encrypted exactly as the model's "encrypted" cast does.
            $now = now();
            foreach (array_chunk($report->toAdd, 1000, true) as $chunk) {
                $rows = [];
                foreach ($chunk as $iccid => $extra) {
                    $rows[] = [
                        'iccid' => (string) $iccid, 'supplier' => $supplier, 'network' => $network, 'type' => $type,
                        'sim_batch_id' => $batch->id, 'status' => SimStatus::InStock->value,
                        'activation_code' => $extra['code'] === null ? null : Crypt::encryptString($extra['code']),
                        'sku' => $extra['sku'], 'imsi' => $extra['imsi'],
                        'pin1' => self::enc($extra['pin1']), 'puk1' => self::enc($extra['puk1']),
                        'pin2' => self::enc($extra['pin2']), 'puk2' => self::enc($extra['puk2']),
                        'created_at' => $now, 'updated_at' => $now,
                    ];
                }
                Sim::insert($rows);
            }
        });

        $report->applied = true;

        return $report;
    }

    private function validateTarget(string $supplier, string $type): void
    {
        if (config("suppliers.{$supplier}") === null) {
            throw new InvalidArgumentException("Unknown supplier {$supplier}.");
        }
        if (! in_array($type, ['physical', 'esim'], true)) {
            throw new InvalidArgumentException('Type must be physical or esim.');
        }
    }

    /** @return array{0: list<string>, 1: iterable<int, array<string, string>>} */
    private function read(string $path): array
    {
        if (! is_readable($path)) {
            throw new RuntimeException("Cannot read {$path}.");
        }

        $file = new SplFileObject($path);
        $file->setCsvControl($this->delimiter($path));
        $file->setFlags(SplFileObject::READ_CSV | SplFileObject::SKIP_EMPTY | SplFileObject::READ_AHEAD | SplFileObject::DROP_NEW_LINE);

        $header = null;
        $rows = [];
        foreach ($file as $i => $cells) {
            if (! is_array($cells) || $cells === [null]) {
                continue;
            }
            if ($header === null) {
                $cells[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $cells[0]); // Excel's BOM
                $header = array_map(fn ($h) => trim((string) $h), $cells);

                continue;
            }
            $rows[$i + 1] = array_combine($header, array_pad(array_slice($cells, 0, count($header)), count($header), ''));
        }

        if ($header === null) {
            throw new RuntimeException('The file is empty.');
        }

        return [$header, $rows];
    }

    /**
     * @param  list<string>  $header
     * @param  array<string, string|null>  $columns
     * @return array{iccid: string, code: ?string, smdp: ?string, matching: ?string, sku: ?string, imsi: ?string, pin1: ?string, puk1: ?string, pin2: ?string, puk2: ?string}
     */
    private function map(array $header, string $type, array $columns): array
    {
        $find = function (?string $given, array $guesses) use ($header): ?string {
            if ($given !== null && $given !== '') {
                if (! in_array($given, $header, true)) {
                    throw new InvalidArgumentException("Column \"{$given}\" is not in the file.");
                }

                return $given;
            }
            foreach ($header as $h) {
                if (in_array(strtolower(preg_replace('/[\s_\-.+]/', '', $h)), $guesses, true)) {
                    return $h;
                }
            }

            return null;
        };

        $map = [
            'iccid' => $find($columns['iccid'] ?? null, self::ICCID_HEADERS),
            'code' => null, 'smdp' => null, 'matching' => null,
            'sku' => $find($columns['sku'] ?? null, self::SKU_HEADERS),
            'imsi' => $find($columns['imsi'] ?? null, self::IMSI_HEADERS),
        ];
        foreach (self::CODE_COLUMNS as $field => $guesses) {
            $map[$field] = $find($columns[$field] ?? null, $guesses);
        }
        if ($map['iccid'] === null) {
            throw new InvalidArgumentException('No ICCID column found; name it with --iccid-column. Columns: '.implode(', ', $header));
        }

        if ($type === 'esim') {
            $map['code'] = $find($columns['code'] ?? null, self::CODE_HEADERS);
            $map['smdp'] = $find($columns['smdp'] ?? null, self::SMDP_HEADERS);
            $map['matching'] = $find($columns['matching'] ?? null, self::MATCHING_HEADERS);
            if ($map['code'] === null && ($map['smdp'] === null || $map['matching'] === null)) {
                throw new InvalidArgumentException('eSIM file: no activation code column, nor SM-DP+ and matching ID columns. Columns: '.implode(', ', $header));
            }
        }

        return $map;
    }

    private static function enc(?string $value): ?string
    {
        return $value === null ? null : Crypt::encryptString($value);
    }

    /** The separator that splits the header line into the most columns. */
    private function delimiter(string $path): string
    {
        $handle = fopen($path, 'r');
        $first = '';
        while ($handle && ($line = fgets($handle)) !== false) {
            if (trim($line) !== '') {
                $first = $line;
                break;
            }
        }
        if ($handle) {
            fclose($handle);
        }

        $best = ',';
        $most = 0;
        foreach (self::DELIMITERS as $d) {
            $n = substr_count($first, $d);
            if ($n > $most) {
                [$best, $most] = [$d, $n];
            }
        }

        return $best;
    }

    /** @param  array<string, string>  $row */
    private function cell(array $row, ?string $column, int $max): ?string
    {
        if ($column === null) {
            return null;
        }
        $value = trim((string) ($row[$column] ?? ''));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    /** @param  array<string, string>  $row */
    private function activationCode(array $row, array $map): ?string
    {
        if ($map['code'] !== null && trim((string) ($row[$map['code']] ?? '')) !== '') {
            return trim($row[$map['code']]);
        }
        if ($map['smdp'] !== null && $map['matching'] !== null) {
            $smdp = trim((string) ($row[$map['smdp']] ?? ''));
            $matching = trim((string) ($row[$map['matching']] ?? ''));
            if ($smdp !== '' && $matching !== '') {
                return "LPA:1\${$smdp}\${$matching}";
            }
        }

        return null;
    }
}
