<?php

namespace Modules\Invoicing\Actions;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Auth\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Models\InvoiceItem;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Support\SpreadsheetReader;
use Modules\Subscription\Services\EntitlementService;
use Modules\Workspace\Models\Business;

class ImportQuotesAction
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
                    if ($val === '') {
                        continue;
                    }
                    if ($normalizedMap !== null) {
                        if (isset($normalizedMap[$key])) {
                            $mapped[$normalizedMap[$key]] = $val;
                        }
                    } else {
                        $mapped[$key] = $val;
                    }
                }

                $customerName = $mapped['customer_name'] ?? $mapped['client_name'] ?? $mapped['customer'] ?? $mapped['client'] ?? '';
                $customerEmail = $mapped['customer_email'] ?? $mapped['client_email'] ?? $mapped['email'] ?? '';
                $customerPhone = $mapped['customer_phone'] ?? $mapped['client_phone'] ?? $mapped['phone'] ?? '';

                if ($customerName === '') {
                    if (count($errors) < 20) {
                        $errors[] = "Row {$rowNumber}: 'Customer Name' is required.";
                    }
                    continue;
                }

                $rawDocType = strtolower(trim($mapped['document_type'] ?? $mapped['type'] ?? Invoice::DOC_QUOTATION));
                $documentType = in_array($rawDocType, ['proforma', 'proforma_invoice', 'proforma invoice'], true)
                    ? Invoice::DOC_PROFORMA
                    : Invoice::DOC_QUOTATION;

                $defaultPrefix = $documentType === Invoice::DOC_PROFORMA ? 'PRO-IMP-' : 'QTN-IMP-';
                $quoteNumber = $mapped['quote_number'] ?? $mapped['quote_no'] ?? $mapped['invoice_number'] ?? ($defaultPrefix.strtoupper(Str::random(6)));
                if (Invoice::where('business_id', $business->id)->where('invoice_number', $quoteNumber)->exists()) {
                    $skipped++;
                    continue;
                }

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

                $issueDate = $this->parseDate($mapped['issue_date'] ?? '') ?? now()->toDateString();
                $dueDate = $this->parseDate($mapped['due_date'] ?? $mapped['valid_until'] ?? '') ?? now()->addDays(14)->toDateString();

                $rawApproval = strtolower(trim($mapped['approval_status'] ?? $mapped['status'] ?? Invoice::APPROVAL_PENDING));
                $allowedApprovals = [
                    Invoice::APPROVAL_PENDING,
                    Invoice::APPROVAL_SENT,
                    Invoice::APPROVAL_APPROVED,
                    Invoice::APPROVAL_REJECTED,
                ];
                $approvalStatus = in_array($rawApproval, $allowedApprovals, true)
                    ? $rawApproval
                    : Invoice::APPROVAL_PENDING;
                $status = in_array($approvalStatus, [Invoice::APPROVAL_SENT, Invoice::APPROVAL_APPROVED], true)
                    ? Invoice::STATUS_SENT
                    : Invoice::STATUS_DRAFT;

                $quantity = max(0.01, (float) ($mapped['quantity'] ?? 1));
                $unitPriceNaira = $this->parseMoney($mapped['unit_price_ngn'] ?? $mapped['amount_ngn'] ?? $mapped['total_ngn'] ?? '0');
                $unitPriceKobo = (int) round($unitPriceNaira * 100);
                $subtotalKobo = (int) round($quantity * $unitPriceKobo);

                $vatRate = max(0.0, (float) ($mapped['vat_rate'] ?? 0));
                $vatKobo = (int) round($subtotalKobo * ($vatRate / 100));
                $totalKobo = $subtotalKobo + $vatKobo;

                $quote = Invoice::forceCreate([
                    'business_id' => $business->id,
                    'customer_id' => $customer->id,
                    'document_type' => $documentType,
                    'invoice_number' => mb_substr($quoteNumber, 0, 50),
                    'public_token' => Str::random(24),
                    'issue_date' => $issueDate,
                    'due_date' => $dueDate,
                    'status' => $status,
                    'approval_status' => $approvalStatus,
                    'sent_at' => $status === Invoice::STATUS_SENT ? now() : null,
                    'lpo_number' => isset($mapped['lpo_number']) ? mb_substr($mapped['lpo_number'], 0, 80) : null,
                    'notes' => isset($mapped['notes']) ? mb_substr($mapped['notes'], 0, 1000) : null,
                    'subtotal_kobo' => $subtotalKobo,
                    'vat_rate' => $vatRate,
                    'vat_kobo' => $vatKobo,
                    'total_kobo' => $totalKobo,
                    'net_payable_kobo' => $totalKobo,
                    'paid_kobo' => 0,
                ]);

                $defaultDesc = $documentType === Invoice::DOC_PROFORMA
                    ? 'Imported Proforma Item'
                    : 'Imported Quotation Item';

                InvoiceItem::create([
                    'invoice_id' => $quote->id,
                    'description' => mb_substr($mapped['description'] ?? $defaultDesc, 0, 255),
                    'quantity' => $quantity,
                    'unit_price_kobo' => $unitPriceKobo,
                    'tax_treatment' => $vatRate > 0 ? Invoice::TAX_TAXABLE : Invoice::TAX_EXEMPT,
                    'discount_kobo' => 0,
                    'line_total_kobo' => $subtotalKobo,
                    'vat_kobo' => $vatKobo,
                ]);

                $imported++;
            }
        });

        $this->audit->log($business, $actor, 'quote.import', null, [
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
