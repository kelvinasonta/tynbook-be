<?php

namespace Modules\Shared\Support;

use Illuminate\Http\UploadedFile;
use SimpleXMLElement;
use ZipArchive;

/**
 * Dependency-free CSV, TSV, and XLSX (OOXML) reader.
 */
final class SpreadsheetReader
{
    private const MAX_XLSX_XML_BYTES = 5_242_880;

    /**
     * @return list<string>
     */
    public static function getXlsxSheetNames(string $path): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            return [];
        }

        try {
            $workbook = self::readZipXml($zip, 'xl/workbook.xml');
            if ($workbook === null) {
                return [];
            }
            $workbook->registerXPathNamespace('main', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $names = [];
            foreach ($workbook->xpath('//main:sheet') ?: [] as $sheet) {
                $name = (string) ($sheet['name'] ?? '');
                if ($name !== '') {
                    $names[] = $name;
                }
            }

            return $names;
        } finally {
            $zip->close();
        }
    }

    /**
     * @return array{headers: list<string>, preview_rows: list<list<string>>, total_rows: int, sheets: list<string>, active_sheet: ?string}
     */
    public static function inspect(UploadedFile $file, string $encoding = 'auto', ?string $sheetName = null): array
    {
        $sheets = [];
        $activeSheet = $sheetName;
        if (strtolower($file->getClientOriginalExtension()) === 'xlsx') {
            $sheets = self::getXlsxSheetNames($file->getRealPath());
            if ($sheets !== [] && ($activeSheet === null || ! in_array($activeSheet, $sheets, true))) {
                $activeSheet = $sheets[0];
            }
        }

        $rows = self::parseRows($file, $encoding, $activeSheet);
        if ($rows === []) {
            return [
                'headers' => [],
                'preview_rows' => [],
                'total_rows' => 0,
                'sheets' => $sheets,
                'active_sheet' => $activeSheet,
            ];
        }

        $headers = array_map(
            fn ($h) => preg_replace('/^\xEF\xBB\xBF/', '', trim((string) $h)) ?? trim((string) $h),
            array_shift($rows) ?? []
        );

        $nonEmpty = array_values(array_filter(
            $rows,
            fn ($row) => count(array_filter($row, fn ($v) => trim((string) $v) !== '')) > 0
        ));

        return [
            'headers' => $headers,
            'preview_rows' => array_slice($nonEmpty, 0, 5),
            'total_rows' => count($nonEmpty),
            'sheets' => $sheets,
            'active_sheet' => $activeSheet,
        ];
    }

    /**
     * @return list<list<string>>
     */
    public static function parseRows(UploadedFile $file, string $encoding = 'auto', ?string $sheetName = null): array
    {
        $ext = strtolower($file->getClientOriginalExtension());
        if ($ext === 'xlsx') {
            return self::parseXlsx($file->getRealPath(), $sheetName);
        }

        $raw = file_get_contents($file->getRealPath());
        if ($raw === false || $raw === '') {
            return [];
        }

        $utf8 = self::convertToUtf8($raw, $encoding);
        $handle = fopen('php://temp', 'r+b');
        if ($handle === false) {
            return [];
        }

        try {
            fwrite($handle, $utf8);
            rewind($handle);

            $firstLine = fgets($handle);
            if ($firstLine === false) {
                return [];
            }

            $delimiter = ($ext === 'tsv' || (substr_count($firstLine, "\t") > substr_count($firstLine, ',')))
                ? "\t"
                : ',';

            rewind($handle);
            $rows = [];
            while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
                $rows[] = array_map(fn ($v) => (string) ($v ?? ''), $row);
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }

    private static function convertToUtf8(string $raw, string $encoding): string
    {
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
            if ($encoding === 'auto') {
                return $raw;
            }
        }

        if (str_starts_with($raw, "\xFF\xFE")) {
            return mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
        }
        if (str_starts_with($raw, "\xFE\xFF")) {
            return mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
        }

        if ($encoding !== 'auto') {
            return mb_convert_encoding($raw, 'UTF-8', $encoding);
        }

        if (mb_check_encoding($raw, 'UTF-8')) {
            return $raw;
        }

        return mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
    }

    /**
     * @return list<list<string>>
     */
    private static function parseXlsx(string $path, ?string $sheetName = null): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            return [];
        }

        try {
            $sharedStrings = [];
            $ss = self::readZipXml($zip, 'xl/sharedStrings.xml');
            if ($ss !== null) {
                foreach ($ss->si as $si) {
                    if (isset($si->t)) {
                        $sharedStrings[] = (string) $si->t;
                    } else {
                        $text = '';
                        foreach ($si->r as $run) {
                            $text .= (string) ($run->t ?? '');
                        }
                        $sharedStrings[] = $text;
                    }
                }
            }

            $sheetPath = self::resolveXlsxSheetPath($zip, $sheetName);
            $sheet = self::readZipXml($zip, $sheetPath);
            if ($sheet === null || ! isset($sheet->sheetData)) {
                return [];
            }

            $rows = [];
            foreach ($sheet->sheetData->row as $rowNode) {
                $row = [];
                $colIdx = 0;
                foreach ($rowNode->c as $cell) {
                    $ref = (string) ($cell['r'] ?? '');
                    if ($ref !== '' && preg_match('/^([A-Z]+)/i', $ref, $m)) {
                        $colIdx = self::columnLettersToIndex($m[1]);
                    }
                    while (count($row) < $colIdx) {
                        $row[] = '';
                    }
                    $type = (string) ($cell['t'] ?? '');
                    $value = '';
                    if ($type === 's') {
                        $idx = (int) ($cell->v ?? 0);
                        $value = $sharedStrings[$idx] ?? '';
                    } elseif ($type === 'inlineStr') {
                        $value = (string) ($cell->is->t ?? '');
                    } else {
                        $value = (string) ($cell->v ?? '');
                    }
                    $row[$colIdx] = $value;
                    $colIdx++;
                }
                $rows[] = $row;
            }

            return $rows;
        } finally {
            $zip->close();
        }
    }

    private static function resolveXlsxSheetPath(ZipArchive $zip, ?string $sheetName): string
    {
        if ($sheetName === null || $sheetName === '') {
            return 'xl/worksheets/sheet1.xml';
        }

        $workbook = self::readZipXml($zip, 'xl/workbook.xml');
        $rels = self::readZipXml($zip, 'xl/_rels/workbook.xml.rels');
        if ($workbook === null || $rels === null) {
            return 'xl/worksheets/sheet1.xml';
        }

        $workbook->registerXPathNamespace('main', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $relMap = [];
        foreach ($rels->Relationship as $rel) {
            $relMap[(string) $rel['Id']] = (string) $rel['Target'];
        }

        foreach ($workbook->xpath('//main:sheet') ?: [] as $sheet) {
            if ((string) ($sheet['name'] ?? '') === $sheetName) {
                $rAttrs = $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                $rId = (string) ($rAttrs['id'] ?? '');
                if ($rId !== '' && isset($relMap[$rId])) {
                    $target = ltrim($relMap[$rId], '/');
                    if (str_contains($target, '..')) {
                        return 'xl/worksheets/sheet1.xml';
                    }

                    return str_starts_with($target, 'xl/') ? $target : "xl/{$target}";
                }
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    private static function readZipXml(ZipArchive $zip, string $entryName): ?SimpleXMLElement
    {
        if (str_contains($entryName, '..')) {
            return null;
        }

        $stat = $zip->statName($entryName);
        if (! is_array($stat) || ($stat['size'] ?? 0) > self::MAX_XLSX_XML_BYTES) {
            return null;
        }

        $xml = $zip->getFromName($entryName);
        if ($xml === false || strlen($xml) > self::MAX_XLSX_XML_BYTES) {
            return null;
        }

        $parsed = @simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);

        return $parsed instanceof SimpleXMLElement ? $parsed : null;
    }

    private static function columnLettersToIndex(string $letters): int
    {
        $letters = strtoupper($letters);
        $idx = 0;
        for ($i = 0, $len = strlen($letters); $i < $len; $i++) {
            $idx = $idx * 26 + (ord($letters[$i]) - 64);
        }

        return max(0, $idx - 1);
    }
}
