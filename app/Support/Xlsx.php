<?php

namespace App\Support;

use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * A small reader for Excel .xlsx files (the first sheet, values only), streamed so a 30,000-row sheet stays light.
 * Used for uploads such as PWG's activation footprint (owner, Dec 10 2026), without a spreadsheet library.
 */
final class Xlsx
{
    public static function is(string $path): bool
    {
        $z = new ZipArchive;
        if ($z->open($path, ZipArchive::RDONLY) !== true) {
            return false;
        }
        $ok = $z->locateName('xl/workbook.xml') !== false;
        $z->close();

        return $ok;
    }

    /** Writes the first sheet as CSV to $csv; returns the number of rows written. */
    public static function toCsv(string $path, string $csv): int
    {
        $z = new ZipArchive;
        if ($z->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Not an Excel file.');
        }
        $shared = [];
        if (($xml = $z->getFromName('xl/sharedStrings.xml')) !== false) {
            $r = new XMLReader;
            $r->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT);
            $text = null;
            while ($r->read()) {
                if ($r->nodeType === XMLReader::ELEMENT && $r->localName === 'si') {
                    $text = '';
                } elseif ($r->nodeType === XMLReader::ELEMENT && $r->localName === 't' && $text !== null) {
                    $text .= $r->readString();
                } elseif ($r->nodeType === XMLReader::END_ELEMENT && $r->localName === 'si') {
                    $shared[] = (string) $text;
                    $text = null;
                }
            }
            unset($xml);
        }
        $sheet = self::firstSheet($z);
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
        if ($z->extractTo(dirname($tmp).'/'.basename($tmp).'-x', $sheet) !== true) {
            throw new RuntimeException('The sheet could not be read.');
        }
        $z->close();
        $sheetPath = dirname($tmp).'/'.basename($tmp).'-x/'.$sheet;

        $out = fopen($csv, 'w');
        $r = new XMLReader;
        $r->open($sheetPath, null, LIBXML_NONET | LIBXML_COMPACT);
        $rows = 0;
        $row = null;
        $col = 0;
        $type = '';
        while ($r->read()) {
            if ($r->nodeType === XMLReader::ELEMENT && $r->localName === 'row') {
                $row = [];
            } elseif ($r->nodeType === XMLReader::ELEMENT && $r->localName === 'c' && $row !== null) {
                $col = self::col((string) $r->getAttribute('r'), count($row));
                $type = (string) $r->getAttribute('t');
                $row[$col] ??= '';
            } elseif ($r->nodeType === XMLReader::ELEMENT && ($r->localName === 'v' || ($r->localName === 't' && $type === 'inlineStr')) && $row !== null) {
                $v = $r->readString();
                $row[$col] = $type === 's' ? ($shared[(int) $v] ?? '') : $v;
            } elseif ($r->nodeType === XMLReader::END_ELEMENT && $r->localName === 'row' && $row !== null) {
                if ($row !== []) {
                    $line = array_fill(0, max(array_keys($row)) + 1, '');
                    foreach ($row as $i => $v) {
                        $line[$i] = $v;
                    }
                    fputcsv($out, $line, ',', '"', '');
                    $rows++;
                }
                $row = null;
            }
        }
        $r->close();
        fclose($out);
        @unlink($sheetPath);
        @rmdir(dirname($sheetPath));
        @rmdir(dirname($tmp).'/'.basename($tmp).'-x');
        @unlink($tmp);

        return $rows;
    }

    /** "C12" → 2 (0-based); a cell without a reference follows the previous one. */
    private static function col(string $ref, int $next): int
    {
        if (! preg_match('/^([A-Z]+)/', $ref, $m)) {
            return $next;
        }
        $n = 0;
        foreach (str_split($m[1]) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return $n - 1;
    }

    private static function firstSheet(ZipArchive $z): string
    {
        // the workbook's first sheet, through its relationship; else the first worksheet file
        $wb = (string) $z->getFromName('xl/workbook.xml');
        $rels = (string) $z->getFromName('xl/_rels/workbook.xml.rels');
        if (preg_match('/<sheet\b[^>]*\br:id="([^"]+)"/', $wb, $m) && preg_match('/<Relationship\b[^>]*Id="'.preg_quote($m[1], '/').'"[^>]*Target="([^"]+)"/', $rels, $t)
            || preg_match('/<sheet\b[^>]*\br:id="([^"]+)"/', $wb, $m) && preg_match('/<Relationship\b[^>]*Target="([^"]+)"[^>]*Id="'.preg_quote($m[1], '/').'"/', $rels, $t)) {
            $target = ltrim(str_starts_with($t[1], '/') ? substr($t[1], 1) : 'xl/'.$t[1], '/');
            if ($z->locateName($target) !== false) {
                return $target;
            }
        }
        for ($i = 0; $i < $z->numFiles; $i++) {
            $name = (string) $z->getNameIndex($i);
            if (preg_match('#^xl/worksheets/[^/]+\.xml$#', $name)) {
                return $name;
            }
        }
        throw new RuntimeException('No sheet in the Excel file.');
    }
}
