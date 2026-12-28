<?php

namespace Modules\Invoicing\Actions;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\RecurringInvoice;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Support\SpreadsheetReader;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Models\Business;

class ImportRecurringInvoicesAction
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly EntitlementService $entitlements,
    ) {}

    /**
     * @return array{headers: list<string>, preview_rows: list<list<string>>, total_rows: int, sheets: list<string>, active_sheet: ?string}
     */
    public function inspect(UploadedFile $file, string $encoding = 'auto', ?string $sheetName = null): array
    {
        return SpreadsheetReader::inspect($file, $encoding, $sheetName);
    }

    /**
     * @param  array<string, string>|null  $fieldMap
     * @return array{imported_count: int, skipped_count: int, errors: list<string>}
     */
    public function execute(
        Business $business,
        User $actor,
        UploadedFile $file,
        ?string $ipAddress = null,
        string $encoding = 'auto',
        ?array $fieldMap = null,
        ?string $sheetName = null,
    ): array {
        $rows = SpreadsheetReader::parseRows($file, $encoding, $sheetName);
        if ($rows === []) {
            return ['imported_count' => 0, 'skipped_count' => 0, 'errors' => ['Uploaded file is empty or unreadable.']];
        }

        $rawHeaders = array_shift($rows);
        if (! is_array($rawHeaders) || $rawHeaders === []) {
            return ['imported_count' => 0, 'skipped_count' => 0, 'errors' => ['File is missing header columns.']];
        }

        $headers = array_map(fn ($h) => $this->normalizeHeader((string) $h), $rawHeaders);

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

        $customerLimit = $this->entitlements->planFor($business)['customers_limit'] ?? null;
        $currentCustomerCount = $customerLimit !== null ? $business->customers()->count() : 0;

        $imported = 0;
        $skipped = 0;
        $errors = [];
        $rowNumber = 1;

        DB::transaction(function () use (
            $rows,
            $headers,
            $normalizedMap,
            $business,
            $actor,
            $customerLimit,
            &$currentCustomerCount,
            &$imported,
            &$skipped,
            &$errors,
            &$rowNumber
        ): void {
            if ($customerLimit !== null) {
                $lockedBusiness = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
                $currentCustomerCount = $lockedBusiness->customers()->count();
            }
            foreach ($rows as $row) {
                $rowNumber++;
                if (count(array_filter($row, fn ($v) => trim((string) $v) !== '')) === 0) {
                    continue;
                }

                $mapped = [];
                foreach ($headers as $idx => $key) {
                    if ($key === '') {
                        continue;
                    }
                    $val = isset($row[$idx]) ? trim((string) $row[$idx]) : '';
                    if ($normalizedMap !== null) {
                        if (isset($normalizedMap[$key])) {
                            $mapped[$normalizedMap[$key]] = $val;
                        }
                    } else {
                        $mapped[$key] = $val;
                    }
                }

                $customerName = trim((string) ($mapped['customer_name'] ?? $mapped['customer'] ?? $mapped['client_name'] ?? ''));
                if ($customerName === '') {
                    $skipped++;
                    $errors[] = "Row {$rowNumber}: missing customer_name.";
                    continue;
                }

                $title = trim((string) ($mapped['title'] ?? $mapped['schedule_title'] ?? $mapped['description'] ?? ''));
                if ($title === '') {
                    $title = "{$customerName} Retainer";
                }

                $customerEmail = trim((string) ($mapped['customer_email'] ?? $mapped['email'] ?? ''));
                $customerPhone = trim((string) ($mapped['customer_phone'] ?? $mapped['phone'] ?? ''));
                $existingCustomer = $this->findExistingCustomer($business, $customerName, $customerEmail, $customerPhone);
                if (! $existingCustomer && $customerLimit !== null && $currentCustomerCount >= (int) $customerLimit) {
                    $skipped++;
                    if (count($errors) < 20) {
                        $errors[] = "Row {$rowNumber}: Customer quota ({$customerLimit}) reached for your current plan.";
                    }
                    continue;
                }

                $customer = $existingCustomer ?? $this->createCustomer($business, $customerName, $customerEmail, $customerPhone);
                if (! $existingCustomer) {
                    $currentCustomerCount++;
                }

                $rawFreq = strtolower(trim((string) ($mapped['frequency'] ?? 'monthly')));
                $frequency = match ($rawFreq) {
                    'weekly', 'week' => RecurringInvoice::FREQ_WEEKLY,
                    'quarterly', 'quarter' => RecurringInvoice::FREQ_QUARTERLY,
                    'yearly', 'annual', 'annually', 'year' => RecurringInvoice::FREQ_YEARLY,
                    default => RecurringInvoice::FREQ_MONTHLY,
                };

                $startDate = $this->parseDate((string) ($mapped['start_date'] ?? '')) ?? now()->toDateString();
                $endDate = $this->parseDate((string) ($mapped['end_date'] ?? ''));
                $dueDays = max(0, min(365, (int) ($mapped['due_days'] ?? 14)));

                $description = trim((string) ($mapped['description'] ?? $mapped['item'] ?? $title)) ?: $title;
                $qty = max(0.01, (float) ($mapped['quantity'] ?? $mapped['qty'] ?? 1));
                $unitPriceNgn = $this->parseMoney((string) ($mapped['unit_price_ngn'] ?? $mapped['unit_price'] ?? $mapped['amount'] ?? '0'));
                $unitPriceKobo = (int) round($unitPriceNgn * 100);

                $vatRate = isset($mapped['vat_rate']) && $mapped['vat_rate'] !== ''
                    ? max(0.0, (float) $mapped['vat_rate'])
                    : (float) ($business->default_vat_rate ?? 7.5);
                $whtRate = isset($mapped['wht_rate']) && $mapped['wht_rate'] !== ''
                    ? max(0.0, (float) $mapped['wht_rate'])
                    : (float) ($business->default_wht_rate ?? 0.0);

                RecurringInvoice::create([
                    'business_id' => $business->id,
                    'customer_id' => $customer->id,
                    'created_by' => $actor->id,
                    'title' => mb_substr($title, 0, 160),
                    'frequency' => $frequency,
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'next_billing_date' => $startDate,
                    'due_days' => $dueDays,
                    'status' => RecurringInvoice::STATUS_ACTIVE,
                    'auto_send_email' => true,
                    'send_reminders' => true,
                    'vat_rate' => $vatRate,
                    'wht_rate' => $whtRate,
                    'discount_type' => 'none',
                    'discount_value' => 0,
                    'discount_fixed_kobo' => 0,
                    'items' => [
                        [
                            'description' => mb_substr($description, 0, 255),
                            'quantity' => $qty,
                            'unit_price_kobo' => $unitPriceKobo,
                            'tax_treatment' => 'taxable',
                        ],
                    ],
                    'notes' => trim((string) ($mapped['notes'] ?? '')) ?: null,
                ]);

                $imported++;
            }
        });

        $this->audit->log($business, $actor, 'recurring_invoice.import', null, [
            'imported_count' => $imported,
            'skipped_count' => $skipped,
            'error_count' => count($errors),
        ], $ipAddress);

        return [
            'imported_count' => $imported,
            'skipped_count' => $skipped,
            'errors' => $errors,
        ];
    }

    private function findExistingCustomer(Business $business, string $name, string $email, string $phone): ?Customer
    {
        if ($email !== '') {
            $byEmail = Customer::where('business_id', $business->id)->where('email', $email)->first();
            if ($byEmail) {
                return $byEmail;
            }
        }
        if ($phone !== '') {
            $byPhone = Customer::where('business_id', $business->id)->where('phone', $phone)->first();
            if ($byPhone) {
                return $byPhone;
            }
        }

        return Customer::where('business_id', $business->id)->where('name', $name)->first();
    }

    private function createCustomer(Business $business, string $name, string $email, string $phone): Customer
    {
        return Customer::create([
            'business_id' => $business->id,
            'name' => mb_substr($name, 0, 120),
            'email' => $email !== '' ? mb_substr($email, 0, 120) : null,
            'phone' => $phone !== '' ? mb_substr($phone, 0, 30) : '00000000000',
            'customer_type' => 'business',
            'currency' => $business->currency ?: 'NGN',
        ]);
    }

    private function normalizeHeader(string $header): string
    {
        $clean = preg_replace('/^\xEF\xBB\xBF/', '', trim($header)) ?? trim($header);

        return trim((string) preg_replace('/[^a-z0-9]+/i', '_', strtolower($clean)), '_');
    }

    private function parseDate(string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        $ts = strtotime($value);

        return $ts !== false ? date('Y-m-d', $ts) : null;
    }

    private function parseMoney(string $value): float
    {
        $clean = preg_replace('/[^0-9.-]/', '', $value) ?? '0';

        return max(0.0, (float) $clean);
    }
}
