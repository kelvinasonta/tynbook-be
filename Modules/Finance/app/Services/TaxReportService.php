<?php

namespace Modules\Finance\Services;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\Money;
use Modules\Shared\Services\PlatformBrand;
use Modules\Shared\Support\SecurityHelpers;
use Modules\Shared\Support\SpreadsheetExporter;
use Carbon\Carbon;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TaxReportService
{
    private const REPORT_TYPES = [
        'accountant_vat_wht',
        'monthly_vat',
        'wht_schedule',
    ];

    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(Business $business, ?string $rawFromDate = null, ?string $rawToDate = null): array
    {
        $fromDate = ! empty($rawFromDate)
            ? Carbon::parse($rawFromDate)->toDateString()
            : now()->subMonths(11)->startOfMonth()->toDateString();
        $toDate = ! empty($rawToDate)
            ? Carbon::parse($rawToDate)->toDateString()
            : now()->endOfMonth()->toDateString();

        $invoices = Invoice::where('business_id', $business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereNotIn('status', [Invoice::STATUS_DRAFT, Invoice::STATUS_VOID])
            ->whereBetween('issue_date', [$fromDate, $toDate])
            ->with('customer:id,name,company_name,tin')
            ->orderByDesc('issue_date')
            ->orderByDesc('id')
            ->get();

        $totals = [
            'invoices_count' => $invoices->count(),
            'gross_sales_kobo' => 0,
            'discounts_kobo' => 0,
            'early_discounts_kobo' => 0,
            'late_fees_kobo' => 0,
            'taxable_sales_kobo' => 0,
            'non_taxable_sales_kobo' => 0,
            'zero_rated_sales_kobo' => 0,
            'exempt_sales_kobo' => 0,
            'vat_billed_kobo' => 0,
            'vat_collected_pro_rata_kobo' => 0,
            'wht_deducted_kobo' => 0,
            'wht_credit_notes_received_count' => 0,
            'wht_pending_credit_note_kobo' => 0,
            'net_payable_kobo' => 0,
            'effective_payable_kobo' => 0,
            'total_collected_kobo' => 0,
            'outstanding_kobo' => 0,
            'einvoice_ready_count' => 0,
            'einvoice_cleared_count' => 0,
        ];

        $monthlyMap = [];
        $whtCustomerMap = [];
        $whtCategoryMap = [];
        $invoiceRows = [];

        foreach ($invoices as $inv) {
            $taxable = (int) ($inv->taxable_subtotal_kobo ?? max(0, $inv->subtotal_kobo - ($inv->discount_kobo ?? 0)));
            $nonTaxable = (int) ($inv->non_taxable_subtotal_kobo ?? 0);
            $zeroRated = (int) ($inv->zero_rated_subtotal_kobo ?? 0);
            $exempt = (int) ($inv->exempt_subtotal_kobo ?? 0);
            $vat = (int) $inv->vat_kobo;
            $wht = (int) $inv->wht_kobo;
            $netPayable = (int) $inv->net_payable_kobo;
            $earlyDiscount = (int) ($inv->early_discount_kobo ?? 0);
            $lateFee = (int) ($inv->late_fee_kobo ?? 0);
            $effectivePayable = max(0, $netPayable - $earlyDiscount + $lateFee);
            $paid = (int) $inv->paid_kobo;
            $balance = max(0, $effectivePayable - $paid);

            // Cash-collection ratio VAT estimate using effective payable (net of early discount + late fees)
            $proRataVat = ($vat > 0 && $paid > 0 && $effectivePayable > 0)
                ? ($paid >= $effectivePayable ? $vat : Money::proRata($vat, $paid, $effectivePayable))
                : 0;

            $totals['gross_sales_kobo'] += (int) $inv->subtotal_kobo;
            $totals['discounts_kobo'] += (int) ($inv->discount_kobo ?? 0);
            $totals['early_discounts_kobo'] += $earlyDiscount;
            $totals['late_fees_kobo'] += $lateFee;
            $totals['taxable_sales_kobo'] += $taxable;
            $totals['non_taxable_sales_kobo'] += $nonTaxable;
            $totals['zero_rated_sales_kobo'] += $zeroRated;
            $totals['exempt_sales_kobo'] += $exempt;
            $totals['vat_billed_kobo'] += $vat;
            $totals['vat_collected_pro_rata_kobo'] += $proRataVat;
            $totals['wht_deducted_kobo'] += $wht;
            $totals['net_payable_kobo'] += $netPayable;
            $totals['effective_payable_kobo'] += $effectivePayable;
            $totals['total_collected_kobo'] += $paid;
            $totals['outstanding_kobo'] += $balance;

            if ($wht > 0) {
                if (! empty($inv->wht_credit_note_number)) {
                    $totals['wht_credit_notes_received_count']++;
                } else {
                    $totals['wht_pending_credit_note_kobo'] += $wht;
                }
            }

            if (in_array($inv->einvoice_status, [Invoice::EINVOICE_READY, Invoice::EINVOICE_SUBMITTED], true)) {
                $totals['einvoice_ready_count']++;
            } elseif ($inv->einvoice_status === Invoice::EINVOICE_CLEARED) {
                $totals['einvoice_cleared_count']++;
            }

            $monthKey = $inv->issue_date ? $inv->issue_date->format('Y-m') : now()->format('Y-m');
            if (! isset($monthlyMap[$monthKey])) {
                $monthlyMap[$monthKey] = [
                    'month' => $monthKey,
                    'invoices_count' => 0,
                    'taxable_sales_kobo' => 0,
                    'non_taxable_sales_kobo' => 0,
                    'zero_rated_sales_kobo' => 0,
                    'exempt_sales_kobo' => 0,
                    'vat_kobo' => 0,
                    'vat_collected_pro_rata_kobo' => 0,
                    'wht_kobo' => 0,
                    'early_discounts_kobo' => 0,
                    'late_fees_kobo' => 0,
                    'net_payable_kobo' => 0,
                    'effective_payable_kobo' => 0,
                    'collected_kobo' => 0,
                ];
            }
            $monthlyMap[$monthKey]['invoices_count']++;
            $monthlyMap[$monthKey]['taxable_sales_kobo'] += $taxable;
            $monthlyMap[$monthKey]['non_taxable_sales_kobo'] += $nonTaxable;
            $monthlyMap[$monthKey]['zero_rated_sales_kobo'] += $zeroRated;
            $monthlyMap[$monthKey]['exempt_sales_kobo'] += $exempt;
            $monthlyMap[$monthKey]['vat_kobo'] += $vat;
            $monthlyMap[$monthKey]['vat_collected_pro_rata_kobo'] += $proRataVat;
            $monthlyMap[$monthKey]['wht_kobo'] += $wht;
            $monthlyMap[$monthKey]['early_discounts_kobo'] += $earlyDiscount;
            $monthlyMap[$monthKey]['late_fees_kobo'] += $lateFee;
            $monthlyMap[$monthKey]['net_payable_kobo'] += $netPayable;
            $monthlyMap[$monthKey]['effective_payable_kobo'] += $effectivePayable;
            $monthlyMap[$monthKey]['collected_kobo'] += $paid;

            if ($wht > 0) {
                $cid = (int) $inv->customer_id;
                $custName = $inv->customer?->company_name ?: ($inv->customer?->name ?? 'Customer #'.$cid);
                if (! isset($whtCustomerMap[$cid])) {
                    $whtCustomerMap[$cid] = [
                        'customer_id' => $cid,
                        'customer_name' => $custName,
                        'customer_tin' => $inv->customer?->tin,
                        'invoices_count' => 0,
                        'wht_kobo' => 0,
                        'credit_notes_received' => 0,
                        'pending_credit_note_kobo' => 0,
                    ];
                }
                $whtCustomerMap[$cid]['invoices_count']++;
                $whtCustomerMap[$cid]['wht_kobo'] += $wht;
                if (! empty($inv->wht_credit_note_number)) {
                    $whtCustomerMap[$cid]['credit_notes_received']++;
                } else {
                    $whtCustomerMap[$cid]['pending_credit_note_kobo'] += $wht;
                }

                $cat = $inv->wht_category ?: 'Standard Corporate / Services WHT';
                if (! isset($whtCategoryMap[$cat])) {
                    $whtCategoryMap[$cat] = [
                        'category' => $cat,
                        'invoices_count' => 0,
                        'wht_kobo' => 0,
                    ];
                }
                $whtCategoryMap[$cat]['invoices_count']++;
                $whtCategoryMap[$cat]['wht_kobo'] += $wht;
            }

            $invoiceRows[] = [
                'id' => $inv->id,
                'uuid' => $inv->uuid,
                'invoice_number' => $inv->invoice_number,
                'issue_date' => $inv->issue_date?->format('Y-m-d'),
                'status' => $inv->status,
                'customer_name' => $inv->customer?->company_name ?: $inv->customer?->name,
                'customer_tin' => $inv->customer?->tin,
                'subtotal_kobo' => (int) $inv->subtotal_kobo,
                'discount_kobo' => (int) ($inv->discount_kobo ?? 0),
                'early_discount_kobo' => $earlyDiscount,
                'late_fee_kobo' => $lateFee,
                'taxable_subtotal_kobo' => $taxable,
                'non_taxable_subtotal_kobo' => $nonTaxable,
                'zero_rated_subtotal_kobo' => $zeroRated,
                'exempt_subtotal_kobo' => $exempt,
                'vat_rate' => (float) $inv->vat_rate,
                'vat_kobo' => $vat,
                'vat_collected_pro_rata_kobo' => $proRataVat,
                'wht_rate' => (float) $inv->wht_rate,
                'wht_category' => $inv->wht_category,
                'wht_kobo' => $wht,
                'wht_credit_note_number' => $inv->wht_credit_note_number,
                'net_payable_kobo' => $netPayable,
                'effective_payable_kobo' => $effectivePayable,
                'paid_kobo' => $paid,
                'balance_kobo' => $balance,
                'einvoice_status' => $inv->einvoice_status ?? Invoice::EINVOICE_NOT_SUBMITTED,
                'einvoice_irn' => $inv->einvoice_irn,
            ];
        }

        krsort($monthlyMap);
        $whtByCustomer = array_values($whtCustomerMap);
        usort($whtByCustomer, fn ($a, $b) => $b['wht_kobo'] <=> $a['wht_kobo']);

        $currency = strtoupper(trim((string) ($business->currency ?? 'NGN'))) ?: 'NGN';
        $isNgnWorkspace = $currency === 'NGN';

        return [
            'period' => ['from_date' => $fromDate, 'to_date' => $toDate],
            'tax_profile' => [
                'business_name' => $business->name,
                'currency' => $currency,
                'is_nigerian_workspace' => $isNgnWorkspace,
                'tin' => $business->tin,
                'rc_number' => $business->rc_number,
                'tax_office' => $business->tax_office,
                'vat_registered' => (bool) ($business->vat_registered ?? true),
                'default_vat_rate' => (float) $business->default_vat_rate,
                'wht_agent' => (bool) ($business->wht_agent ?? true),
                'default_wht_rate' => (float) $business->default_wht_rate,
                'einvoice_mode' => $isNgnWorkspace ? ($business->einvoice_mode ?? 'readiness') : 'disabled',
                'einvoice_provider' => $isNgnWorkspace ? $business->einvoice_provider : null,
                'live_clearance_configured' => $isNgnWorkspace
                    && (bool) $business->has_einvoice_credentials
                    && in_array($business->einvoice_mode, ['sandbox', 'production'], true),
                'disclaimer' => $isNgnWorkspace
                    ? 'Calculations follow configured organization/line tax rates. Official government e-invoice clearance and statutory tax filings require direct submission via authorized NRS/FIRS or State IRS portals.'
                    : 'Calculations follow configured organization and line-item tax rates in '.$currency.'. Submit statutory tax returns directly to your local tax authority.',
            ],
            'totals' => $totals,
            'monthly_vat' => array_values($monthlyMap),
            'wht_by_customer' => $whtByCustomer,
            'wht_by_category' => array_values($whtCategoryMap),
            'invoice_tax_rows' => $invoiceRows,
        ];
    }

    public function exportCsv(
        Business $business,
        User $actor,
        string $reportType,
        ?string $rawFromDate = null,
        ?string $rawToDate = null,
        ?string $ipAddress = null,
        string $format = 'csv',
    ): StreamedResponse|BinaryFileResponse {
        $reportType = in_array($reportType, self::REPORT_TYPES, true)
            ? $reportType
            : 'accountant_vat_wht';

        $data = $this->summary($business, $rawFromDate, $rawToDate);

        $this->audit->log($business, $actor, 'report.tax_exported', null, [
            'report_type' => $reportType,
            'format' => $format,
            'from_date' => $data['period']['from_date'] ?? null,
            'to_date' => $data['period']['to_date'] ?? null,
        ], $ipAddress);

        $baseFilename = PlatformBrand::slug().'-tax-'.$reportType.'-'.now()->format('Y-m-d');

        $currency = (string) ($data['tax_profile']['currency'] ?? strtoupper(trim((string) ($business->currency ?? 'NGN'))) ?: 'NGN');

        return SpreadsheetExporter::downloadFromCsvWriter($baseFilename, 'Tax Report', $format, function ($out) use ($reportType, $data, $currency): void {

            if ($reportType === 'monthly_vat') {
                fputcsv($out, [
                    'Month',
                    'Invoices Count',
                    "Taxable Sales ({$currency})",
                    "Zero-Rated Sales ({$currency})",
                    "Exempt Sales ({$currency})",
                    "Non-Taxable / Exempt Sales ({$currency})",
                    "Output VAT Billed ({$currency})",
                    "Pro-Rata VAT Collected ({$currency})",
                    "WHT Deducted ({$currency})",
                    "Early Discounts ({$currency})",
                    "Late Fees ({$currency})",
                    "Net Payable ({$currency})",
                    "Effective Payable ({$currency})",
                    "Collected Cash ({$currency})",
                ]);
                foreach ($data['monthly_vat'] as $row) {
                    fputcsv($out, [
                        self::safeCsvCell($row['month']),
                        $row['invoices_count'],
                        Money::formatDecimal((int) $row['taxable_sales_kobo']),
                        Money::formatDecimal((int) $row['zero_rated_sales_kobo']),
                        Money::formatDecimal((int) $row['exempt_sales_kobo']),
                        Money::formatDecimal((int) $row['non_taxable_sales_kobo']),
                        Money::formatDecimal((int) $row['vat_kobo']),
                        Money::formatDecimal((int) $row['vat_collected_pro_rata_kobo']),
                        Money::formatDecimal((int) $row['wht_kobo']),
                        Money::formatDecimal((int) $row['early_discounts_kobo']),
                        Money::formatDecimal((int) $row['late_fees_kobo']),
                        Money::formatDecimal((int) $row['net_payable_kobo']),
                        Money::formatDecimal((int) $row['effective_payable_kobo']),
                        Money::formatDecimal((int) $row['collected_kobo']),
                    ]);
                }
            } elseif ($reportType === 'wht_schedule') {
                fputcsv($out, [
                    'Customer',
                    'Customer TIN',
                    'Invoices With WHT',
                    "Total WHT Deducted ({$currency})",
                    'Credit Notes Received',
                    "Pending WHT Credit Note ({$currency})",
                ]);
                foreach ($data['wht_by_customer'] as $row) {
                    fputcsv($out, [
                        self::safeCsvCell($row['customer_name']),
                        self::safeCsvCell($row['customer_tin'] ?? ''),
                        $row['invoices_count'],
                        Money::formatDecimal((int) $row['wht_kobo']),
                        $row['credit_notes_received'],
                        Money::formatDecimal((int) $row['pending_credit_note_kobo']),
                    ]);
                }
            } else {
                fputcsv($out, [
                    'Invoice Number',
                    'Issue Date',
                    'Status',
                    'Customer',
                    'Customer TIN',
                    "Gross Subtotal ({$currency})",
                    "Discounts ({$currency})",
                    "Taxable Base ({$currency})",
                    "Zero-Rated Base ({$currency})",
                    "Exempt Base ({$currency})",
                    "Non-Taxable Base ({$currency})",
                    'VAT Rate (%)',
                    "VAT Amount ({$currency})",
                    "Pro-Rata VAT Collected ({$currency})",
                    'WHT Rate (%)',
                    'WHT Category',
                    "WHT Deducted ({$currency})",
                    'WHT Credit Note #',
                    "Early Discount ({$currency})",
                    "Late Fee ({$currency})",
                    "Net Payable ({$currency})",
                    "Effective Payable ({$currency})",
                    "Collected Cash ({$currency})",
                    "Balance Due ({$currency})",
                    'E-Invoice Status',
                    'E-Invoice IRN',
                ]);
                foreach ($data['invoice_tax_rows'] as $row) {
                    fputcsv($out, [
                        self::safeCsvCell($row['invoice_number']),
                        self::safeCsvCell($row['issue_date'] ?? ''),
                        self::safeCsvCell($row['status']),
                        self::safeCsvCell($row['customer_name'] ?? ''),
                        self::safeCsvCell($row['customer_tin'] ?? ''),
                        Money::formatDecimal((int) $row['subtotal_kobo']),
                        Money::formatDecimal((int) $row['discount_kobo']),
                        Money::formatDecimal((int) $row['taxable_subtotal_kobo']),
                        Money::formatDecimal((int) $row['zero_rated_subtotal_kobo']),
                        Money::formatDecimal((int) $row['exempt_subtotal_kobo']),
                        Money::formatDecimal((int) $row['non_taxable_subtotal_kobo']),
                        $row['vat_rate'],
                        Money::formatDecimal((int) $row['vat_kobo']),
                        Money::formatDecimal((int) $row['vat_collected_pro_rata_kobo']),
                        $row['wht_rate'],
                        self::safeCsvCell($row['wht_category'] ?? ''),
                        Money::formatDecimal((int) $row['wht_kobo']),
                        self::safeCsvCell($row['wht_credit_note_number'] ?? ''),
                        Money::formatDecimal((int) $row['early_discount_kobo']),
                        Money::formatDecimal((int) $row['late_fee_kobo']),
                        Money::formatDecimal((int) $row['net_payable_kobo']),
                        Money::formatDecimal((int) $row['effective_payable_kobo']),
                        Money::formatDecimal((int) $row['paid_kobo']),
                        Money::formatDecimal((int) $row['balance_kobo']),
                        self::safeCsvCell($row['einvoice_status']),
                        self::safeCsvCell($row['einvoice_irn'] ?? ''),
                    ]);
                }
            }
        });
    }

    private static function safeCsvCell(mixed $value): string
    {
        $str = (string) ($value ?? '');
        if ($str !== '' && $str[0] === "\n") {
            return "'".$str;
        }

        return SecurityHelpers::sanitizeCsvCell($str);
    }
}
