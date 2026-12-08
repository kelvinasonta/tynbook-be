<?php

namespace Modules\Shared\Support;

use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

/**
 * Dependency-free CSV and XLSX (OOXML) download and file writer helper.
 */
final class SpreadsheetExporter
{
    /**
     * @param  list<string>  $headers
     * @param  iterable<int, list<string|int|float|null>>  $rows
     */
    public static function downloadCsv(string $filename, array $headers, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($headers, $rows): void {
            $fp = fopen('php://output', 'w');
            if ($fp === false) {
                return;
            }
            fputcsv($fp, $headers);
            foreach ($rows as $row) {
                fputcsv($fp, $row);
            }
            fclose($fp);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @param  list<string>  $headers
     * @param  iterable<int, list<string|int|float|null>>  $rows
     */
    public static function writeCsvFile(string $path, array $headers, iterable $rows): void
    {
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $fp = fopen($path, 'w');
        abort_if($fp === false, 500, 'Unable to write CSV export file.');

        fputcsv($fp, $headers);
        foreach ($rows as $row) {
            fputcsv($fp, $row);
        }
        fclose($fp);
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<string|int|float|null>>  $rows
     */
    public static function downloadXlsx(
        string $filename,
        string $sheetName,
        array $headers,
        array $rows
    ): BinaryFileResponse {
        $baseTmp = tempnam(sys_get_temp_dir(), 'tynbook_xlsx_');
        abort_if($baseTmp === false, 500, 'Unable to create Excel export.');
        $tmpXlsx = $baseTmp.'.xlsx';
        @unlink($baseTmp);

        self::writeXlsxFile($tmpXlsx, $sheetName, $headers, $rows);

        return response()
            ->download($tmpXlsx, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'X-Content-Type-Options' => 'nosniff',
            ])
            ->deleteFileAfterSend(true);
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<string|int|float|null>>  $rows
     */
    public static function writeXlsxFile(
        string $path,
        string $sheetName,
        array $headers,
        array $rows
    ): void {
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($path);
            abort(500, 'Unable to build Excel archive.');
        }

        $safeSheetName = htmlspecialchars(mb_substr($sheetName, 0, 31) ?: 'Sheet1', ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $allRows = [$headers, ...$rows];
        $sheetRowsXml = '';
        foreach ($allRows as $rIdx => $row) {
            $rowNum = $rIdx + 1;
            $cellsXml = '';
            foreach ($row as $cIdx => $val) {
                $colRef = self::indexToColumnLetters($cIdx).$rowNum;
                $escaped = htmlspecialchars((string) ($val ?? ''), ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $cellsXml .= "<c r=\"{$colRef}\" t=\"inlineStr\"><is><t>{$escaped}</t></is></c>";
            }
            $sheetRowsXml .= "<row r=\"{$rowNum}\">{$cellsXml}</row>";
        }

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
  <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
</Types>');

        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>');

        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
</Relationships>');

        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets>
    <sheet name="'.$safeSheetName.'" sheetId="1" r:id="rId1"/>
  </sheets>
</workbook>');

        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <sheetData>'.$sheetRowsXml.'</sheetData>
</worksheet>');

        $zip->close();
    }

    /**
     * Stream CSV or build XLSX from any callback that writes CSV rows to a file pointer.
     *
     * @param  callable(resource): void  $writer
     */
    public static function downloadFromCsvWriter(
        string $baseFilename,
        string $sheetName,
        string $format,
        callable $writer
    ): StreamedResponse|BinaryFileResponse {
        if (strtolower($format) !== 'xlsx') {
            return response()->streamDownload(function () use ($writer): void {
                $fp = fopen('php://output', 'w');
                if ($fp === false) {
                    return;
                }
                $writer($fp);
                fclose($fp);
            }, $baseFilename.'.csv', [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        $fp = fopen('php://temp', 'r+');
        abort_if($fp === false, 500, 'Unable to prepare Excel export.');
        $writer($fp);
        rewind($fp);

        $allRows = [];
        while (($row = fgetcsv($fp)) !== false) {
            $allRows[] = array_map(static fn ($cell) => $cell ?? '', $row);
        }
        fclose($fp);

        $headers = array_shift($allRows) ?? [];

        return self::downloadXlsx($baseFilename.'.xlsx', $sheetName, $headers, $allRows);
    }

    private static function indexToColumnLetters(int $index): string
    {
        $letters = '';
        $n = $index + 1;
        while ($n > 0) {
            $rem = ($n - 1) % 26;
            $letters = chr(65 + $rem).$letters;
            $n = intdiv($n - 1, 26);
        }

        return $letters;
    }
}
