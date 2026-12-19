<?php

namespace Modules\Customers\Actions;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Modules\Auth\Models\User;
use Modules\Customers\Data\ImportCustomersData;
use Modules\Customers\Models\Customer;
use Modules\Shared\Services\AuditLogger;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Models\Business;
use SimpleXMLElement;
use ZipArchive;

class ImportCustomersAction
{
    private const MAX_XLSX_XML_BYTES = 5_242_880;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly EntitlementService $entitlements,
    ) {}

    /**
     * @return array{headers: list<string>, preview_rows: list<list<string>>, total_rows: int, sheets: list<string>, active_sheet: ?string}
     */
    public function inspect(UploadedFile $file, string $encoding = 'auto', ?string $sheetName = null): array
    {
        $sheets = [];
        $activeSheet = $sheetName;
        if (strtolower($file->getClientOriginalExtension()) === 'xlsx') {
            $sheets = $this->getXlsxSheetNames($file->getRealPath());
            if ($sheets !== [] && ($activeSheet === null || ! in_array($activeSheet, $sheets, true))) {
                $activeSheet = $sheets[0];
            }
        }

        $rows = $this->parseRows($file, $encoding, $activeSheet);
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
     * @return array{imported_count: int, updated_count: int, skipped_count: int, errors: list<string>}
     */
    public function execute(
        Business $business,
        User $actor,
        ImportCustomersData $data,
        ?string $ipAddress = null,
    ): array {
        $encoding = $data->encoding;
        $duplicateMode = $data->duplicateMode;
        $fieldMap = $data->fieldMap;
        $rows = $this->parseRows($data->file, $encoding, $data->sheet);

        if ($rows === []) {
            return ['imported_count' => 0, 'updated_count' => 0, 'skipped_count' => 0, 'errors' => ['Uploaded file is empty or unreadable.']];
        }

        $rawHeaders = array_shift($rows);
        if (! is_array($rawHeaders) || $rawHeaders === []) {
            return ['imported_count' => 0, 'updated_count' => 0, 'skipped_count' => 0, 'errors' => ['File is missing header columns.']];
        }

        $headers = array_map(
            fn ($h) => $this->normalizeHeader((string) $h),
            $rawHeaders
        );
        $displayHeaders = array_map(
            fn ($h) => preg_replace('/^\xEF\xBB\xBF/', '', trim((string) $h)) ?? trim((string) $h),
            $rawHeaders
        );

        $normalizedMap = null;
        if (is_array($fieldMap) && $fieldMap !== []) {
            $normalizedMap = [];
            foreach ($fieldMap as $sourceHeader => $targetField) {
                $normSource = $this->normalizeHeader((string) $sourceHeader);
                if ($normSource !== '' && is_string($targetField) && $targetField !== '' && $targetField !== 'ignore') {
                    $normalizedMap[$normSource] = $targetField;
                }
            }
        }

        $imported = 0;
        $updated = 0;
        $skipped = 0;
        $errors = [];
        $rowNumber = 1;
        $limit = $this->entitlements->planFor($business)['customers_limit'] ?? null;

        DB::transaction(function () use (
            $rows,
            $headers,
            $displayHeaders,
            $normalizedMap,
            $business,
            $duplicateMode,
            $limit,
            &$imported,
            &$updated,
            &$skipped,
            &$errors,
            &$rowNumber
        ): void {
            $lockedBusiness = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
            $remainingSlots = $limit !== null
                ? max(0, (int) $limit - $lockedBusiness->customers()->count())
                : null;
            $limitNotified = false;

            foreach ($rows as $row) {
                $rowNumber++;

                if (count(array_filter($row, fn ($v) => trim((string) $v) !== '')) === 0) {
                    continue;
                }

                $mapped = [];
                $customFields = [];
                foreach ($headers as $idx => $key) {
                    if ($key === '') {
                        continue;
                    }
                    $val = isset($row[$idx]) ? trim((string) $row[$idx]) : '';
                    if ($normalizedMap !== null) {
                        if (isset($normalizedMap[$key]) && $val !== '') {
                            $target = $normalizedMap[$key];
                            if ($target === 'custom_field') {
                                if (count($customFields) < 25) {
                                    $label = mb_substr($displayHeaders[$idx] ?: $key, 0, 80);
                                    $customFields[$label] = mb_substr($val, 0, 500);
                                }
                            } elseif ($target === 'name' && isset($mapped['name']) && $mapped['name'] !== '') {
                                $mapped['name'] = trim($mapped['name'].' '.$val);
                            } else {
                                $mapped[$target] = $val;
                            }
                        }
                    } else {
                        $mapped[$key] = $val;
                    }
                }

                $firstName = $mapped['first_name'] ?? $mapped['given_name'] ?? '';
                $lastName = $mapped['last_name'] ?? $mapped['family_name'] ?? '';
                $combinedName = trim("{$firstName} {$lastName}");

                $name = $mapped['name']
                    ?? $mapped['full_name']
                    ?? $mapped['fullname']
                    ?? $mapped['contact_name']
                    ?? $mapped['display_name']
                    ?? $combinedName;
                if ($name === '' && $combinedName !== '') {
                    $name = $combinedName;
                }

                $phone = $this->firstNonEmpty($mapped, [
                    'phone',
                    'phone_number',
                    'mobile',
                    'mobile_phone',
                    'mobile_number',
                    'whatsapp_phone_number',
                    'whatsapp_number',
                    'whatsapp_phone',
                    'whatsapp',
                    'phone_1___value',
                    'phone_1_value',
                    'primary_phone',
                ]);
                $workPhone = $this->firstNonEmpty($mapped, [
                    'work_phone',
                    'business_phone',
                    'phone_2___value',
                    'phone_2_value',
                ]);
                $email = $this->firstNonEmpty($mapped, [
                    'email',
                    'e_mail_address',
                    'email_address',
                    'e_mail_1___value',
                    'e_mail_1_value',
                ]);
                $companyName = $this->firstNonEmpty($mapped, [
                    'company_name',
                    'company',
                    'factory_name',
                    'factory',
                    'organization_name',
                    'organization_1___name',
                    'organization_1_name',
                ]);

                if ($name === '' || $phone === '') {
                    if (count($errors) < 20) {
                        $errors[] = "Row {$rowNumber}: 'name' and 'phone' are required.";
                    }
                    continue;
                }

                if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    if (count($errors) < 20) {
                        $errors[] = "Row {$rowNumber}: '{$email}' is not a valid email.";
                    }
                    continue;
                }

                $existing = $duplicateMode === 'create_new'
                    ? null
                    : Customer::where('business_id', $business->id)
                        ->where(function ($q) use ($phone, $email): void {
                            $q->where('phone', $phone);
                            if ($email !== '') {
                                $q->orWhere('email', strtolower($email));
                            }
                        })
                        ->first();

                if ($existing && $duplicateMode === 'skip') {
                    $skipped++;
                    continue;
                }

                $creditLimitNgn = $this->firstNonEmpty($mapped, ['credit_limit_ngn', 'credit_limit']);
                $creditLimitKobo = is_numeric($creditLimitNgn)
                    ? max(0, (int) round(((float) $creditLimitNgn) * 100))
                    : 0;

                $termsRaw = $this->firstNonEmpty($mapped, ['payment_terms_days', 'payment_terms']);
                $termsDays = is_numeric($termsRaw)
                    ? min(365, max(0, (int) $termsRaw))
                    : 14;

                $customerType = strtolower($this->firstNonEmpty($mapped, ['customer_type', 'type']));
                if (! in_array($customerType, ['business', 'individual'], true)) {
                    $customerType = 'business';
                }

                $currency = strtoupper($this->firstNonEmpty($mapped, ['currency']));
                if (! in_array($currency, ['NGN', 'USD', 'GBP', 'EUR', 'GHS', 'KES'], true)) {
                    $currency = $business->currency ?: 'NGN';
                }

                $address = $this->firstNonEmpty($mapped, [
                    'address',
                    'delivery_address',
                    'company_address',
                    'shipping_address',
                    'business_street',
                    'street',
                ]);
                $department = $this->firstNonEmpty($mapped, ['department']);
                $designation = $this->firstNonEmpty($mapped, ['designation', 'job_title', 'title']);
                $website = $this->firstNonEmpty($mapped, ['website', 'website_url', 'web_page']);
                if ($website !== '' && ! filter_var($website, FILTER_VALIDATE_URL)) {
                    $website = '';
                }

                $attributes = [
                    'customer_type' => $customerType,
                    'name' => mb_substr($name, 0, 255),
                    'company_name' => $companyName !== '' ? mb_substr($companyName, 0, 255) : null,
                    'phone' => mb_substr($phone, 0, 32),
                    'work_phone' => $workPhone !== '' ? mb_substr($workPhone, 0, 32) : null,
                    'email' => $email !== '' ? strtolower(mb_substr($email, 0, 255)) : null,
                    'currency' => $currency,
                    'tin' => ($mapped['tin'] ?? '') !== '' ? mb_substr($mapped['tin'], 0, 64) : null,
                    'website' => $website !== '' ? mb_substr($website, 0, 255) : null,
                    'department' => $department !== '' ? mb_substr($department, 0, 120) : null,
                    'designation' => $designation !== '' ? mb_substr($designation, 0, 120) : null,
                    'address' => $address !== '' ? mb_substr($address, 0, 500) : null,
                    'credit_limit_kobo' => $creditLimitKobo,
                    'payment_terms_days' => $termsDays,
                    'portal_enabled' => true,
                    'custom_fields' => $customFields !== [] ? $customFields : null,
                ];

                if ($existing && $duplicateMode === 'overwrite') {
                    if ($customFields !== []) {
                        $attributes['custom_fields'] = array_merge($existing->custom_fields ?? [], $customFields);
                    } else {
                        unset($attributes['custom_fields']);
                    }
                    $existing->update($attributes);
                    $updated++;
                } else {
                    if ($remainingSlots !== null && $remainingSlots <= 0) {
                        $skipped++;
                        if (! $limitNotified) {
                            $errors[] = "Customer limit reached ({$limit}) for your current plan. Upgrade to import more customers.";
                            $limitNotified = true;
                        }
                        continue;
                    }
                    $business->customers()->create($attributes);
                    $imported++;
                    if ($remainingSlots !== null) {
                        $remainingSlots--;
                    }
                }
            }
        });

        if ($imported > 0 || $updated > 0) {
            $this->audit->log($business, $actor, 'customer.imported', null, [
                'imported_count' => $imported,
                'updated_count' => $updated,
                'skipped_count' => $skipped,
                'duplicate_mode' => $duplicateMode,
            ], $ipAddress);
        }

        return [
            'imported_count' => $imported,
            'updated_count' => $updated,
            'skipped_count' => $skipped,
            'errors' => $errors,
        ];
    }

    /**
     * @return list<list<string>>
     */
    private function parseRows(UploadedFile $file, string $encoding = 'auto', ?string $sheetName = null): array
    {
        $ext = strtolower($file->getClientOriginalExtension());
        if ($ext === 'xlsx') {
            return $this->parseXlsx($file->getRealPath(), $sheetName);
        }

        $raw = file_get_contents($file->getRealPath());
        if ($raw === false || $raw === '') {
            return [];
        }

        $utf8 = $this->convertToUtf8($raw, $encoding);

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

    private function convertToUtf8(string $raw, string $encoding): string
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

        $source = $encoding;
        if ($source === 'auto' || $source === '') {
            $detected = mb_detect_encoding($raw, ['UTF-8', 'Windows-1252', 'ISO-8859-1'], true);
            $source = $detected !== false ? $detected : 'UTF-8';
        }

        if (strtoupper($source) === 'UTF-8') {
            return $raw;
        }

        return mb_convert_encoding($raw, 'UTF-8', $source);
    }

    /**
     * @return list<string>
     */
    private function getXlsxSheetNames(string $path): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            return [];
        }

        try {
            return array_values(array_map(
                fn (array $s): string => $s['name'],
                $this->resolveXlsxSheets($zip)
            ));
        } finally {
            $zip->close();
        }
    }

    /**
     * @return list<array{name: string, target: string}>
     */
    private function resolveXlsxSheets(ZipArchive $zip): array
    {
        $relsMap = [];
        $rels = $this->readZipXml($zip, 'xl/_rels/workbook.xml.rels');
        if ($rels !== null) {
            foreach ($rels->Relationship as $rel) {
                $id = (string) $rel['Id'];
                $target = ltrim((string) $rel['Target'], '/');
                if ($target !== '' && ! str_contains($target, '..') && ! str_starts_with($target, 'xl/')) {
                    $target = 'xl/'.$target;
                }
                if ($id !== '' && $target !== '' && ! str_contains($target, '..')) {
                    $relsMap[$id] = $target;
                }
            }
        }

        $sheets = [];
        $wb = $this->readZipXml($zip, 'xl/workbook.xml');
        if ($wb !== null && isset($wb->sheets->sheet)) {
            $index = 1;
            foreach ($wb->sheets->sheet as $sheetNode) {
                $name = trim((string) $sheetNode['name']) ?: "Sheet{$index}";
                $rAttrs = $sheetNode->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                $rId = $rAttrs ? (string) ($rAttrs['id'] ?? '') : '';
                $target = $rId !== '' && isset($relsMap[$rId])
                    ? $relsMap[$rId]
                    : "xl/worksheets/sheet{$index}.xml";
                $sheets[] = ['name' => $name, 'target' => $target];
                $index++;
            }
        }

        if ($sheets === [] && $zip->locateName('xl/worksheets/sheet1.xml') !== false) {
            $sheets[] = ['name' => 'Sheet1', 'target' => 'xl/worksheets/sheet1.xml'];
        }

        return $sheets;
    }

    /**
     * Minimal, dependency-free XLSX reader using ZipArchive + SimpleXML.
     *
     * @return list<list<string>>
     */
    private function parseXlsx(string $path, ?string $sheetName = null): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            return [];
        }

        try {
            $sharedStrings = [];
            $sx = $this->readZipXml($zip, 'xl/sharedStrings.xml');
            if ($sx !== null) {
                foreach ($sx->si as $si) {
                    if (isset($si->t)) {
                        $sharedStrings[] = (string) $si->t;
                    } else {
                        $text = '';
                        foreach ($si->r as $run) {
                            $text .= (string) $run->t;
                        }
                        $sharedStrings[] = $text;
                    }
                }
            }

            $sheets = $this->resolveXlsxSheets($zip);
            $targetPath = 'xl/worksheets/sheet1.xml';
            if ($sheets !== []) {
                $targetPath = $sheets[0]['target'];
                if ($sheetName !== null && $sheetName !== '') {
                    foreach ($sheets as $s) {
                        if ($s['name'] === $sheetName) {
                            $targetPath = $s['target'];
                            break;
                        }
                    }
                }
            }

            $sheet = $this->readZipXml($zip, $targetPath);
            if ($sheet === null || ! isset($sheet->sheetData->row)) {
                return [];
            }

            $rows = [];
            foreach ($sheet->sheetData->row as $rowNode) {
                $row = [];
                foreach ($rowNode->c as $cell) {
                    $ref = (string) $cell['r'];
                    $colLetters = preg_replace('/\d+/', '', $ref) ?? '';
                    $colIndex = $colLetters !== '' ? $this->columnLettersToIndex($colLetters) : count($row);

                    while (count($row) < $colIndex) {
                        $row[] = '';
                    }

                    $type = (string) $cell['t'];
                    $value = '';
                    if ($type === 's') {
                        $idx = (int) $cell->v;
                        $value = $sharedStrings[$idx] ?? '';
                    } elseif ($type === 'inlineStr') {
                        $value = (string) ($cell->is->t ?? '');
                    } else {
                        $value = (string) ($cell->v ?? '');
                    }

                    $row[$colIndex] = $value;
                }
                $rows[] = $row;
            }

            return $rows;
        } finally {
            $zip->close();
        }
    }

    private function columnLettersToIndex(string $letters): int
    {
        $letters = strtoupper($letters);
        $index = 0;
        $len = strlen($letters);
        for ($i = 0; $i < $len; $i++) {
            $index = $index * 26 + (ord($letters[$i]) - 64);
        }

        return max(0, $index - 1);
    }

    /**
     * @param  array<string, string>  $mapped
     * @param  list<string>  $keys
     */
    private function firstNonEmpty(array $mapped, array $keys): string
    {
        foreach ($keys as $key) {
            if (isset($mapped[$key]) && $mapped[$key] !== '') {
                return $mapped[$key];
            }
        }

        return '';
    }

    private function normalizeHeader(string $header): string
    {
        $clean = preg_replace('/^\xEF\xBB\xBF/', '', $header) ?? $header;
        $clean = strtolower(trim($clean));

        return str_replace([' ', '-'], '_', $clean);
    }

    private function readZipXml(ZipArchive $zip, string $entryName): ?SimpleXMLElement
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
}
