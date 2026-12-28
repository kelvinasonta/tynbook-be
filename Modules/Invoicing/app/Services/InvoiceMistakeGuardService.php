<?php

namespace Modules\Invoicing\Services;

use Modules\Invoicing\Models\Invoice;
use Modules\Shared\Services\Money;
use Modules\Workspace\Models\Business;

class InvoiceMistakeGuardService
{
    /**
     * Inspect an invoice for potential duplicates or pricing anomalies before sending.
     *
     * @return array{has_warnings: bool, warnings: list<array<string, mixed>>}
     */
    public function inspect(Business $business, Invoice $invoice): array
    {
        if ($invoice->document_type !== Invoice::DOC_INVOICE) {
            return ['has_warnings' => false, 'warnings' => []];
        }

        $warnings = [];
        $netKobo = (int) $invoice->net_payable_kobo;

        // 1. Duplicate guard: same customer + same amount within the last 7 days
        $duplicate = Invoice::where('business_id', $business->id)
            ->where('customer_id', $invoice->customer_id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->where('id', '!=', $invoice->id)
            ->whereNotIn('status', [Invoice::STATUS_DRAFT, Invoice::STATUS_VOID])
            ->whereBetween('net_payable_kobo', [max(0, $netKobo - 100), $netKobo + 100])
            ->where('issue_date', '>=', now()->subDays(7)->toDateString())
            ->latest('id')
            ->first(['uuid', 'invoice_number', 'issue_date', 'net_payable_kobo']);

        if ($duplicate) {
            $warnings[] = [
                'code' => 'duplicate_invoice',
                'severity' => 'high',
                'title' => 'Possible Duplicate Invoice',
                'message' => "You already issued {$duplicate->invoice_number} for ".Money::formatNaira((int) $duplicate->net_payable_kobo)." on {$duplicate->issue_date?->toDateString()}.",
                'related_invoice_uuid' => $duplicate->uuid,
                'related_invoice_number' => $duplicate->invoice_number,
            ];
        }

        // 2. Pricing anomaly guard: compare against customer's historical average (>= 2 prior invoices)
        $history = Invoice::where('business_id', $business->id)
            ->where('customer_id', $invoice->customer_id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->where('id', '!=', $invoice->id)
            ->whereNotIn('status', [Invoice::STATUS_DRAFT, Invoice::STATUS_VOID])
            ->where('net_payable_kobo', '>', 0)
            ->latest('id')
            ->limit(15)
            ->pluck('net_payable_kobo');

        if ($history->count() >= 2 && $netKobo > 0) {
            $avgKobo = (int) round((float) $history->avg());
            if ($avgKobo > 0 && $netKobo >= ($avgKobo * 3)) {
                $ratio = round($netKobo / $avgKobo, 1);
                $warnings[] = [
                    'code' => 'price_anomaly_high',
                    'severity' => 'medium',
                    'title' => 'Unusually High Amount',
                    'message' => 'This invoice ('.Money::formatNaira($netKobo).") is {$ratio}× this client's typical average (".Money::formatNaira($avgKobo).').',
                ];
            } elseif ($avgKobo > 0 && $netKobo <= (int) floor($avgKobo * 0.2)) {
                $warnings[] = [
                    'code' => 'price_anomaly_low',
                    'severity' => 'medium',
                    'title' => 'Unusually Low Amount',
                    'message' => 'This invoice ('.Money::formatNaira($netKobo).") is under 20% of this client's typical average (".Money::formatNaira($avgKobo).').',
                ];
            }
        }

        // 3. Zero-price line item guard
        $invoice->loadMissing('items');
        $zeroItems = $invoice->items->filter(fn ($it) => (int) $it->unit_price_kobo <= 0)->count();
        if ($zeroItems > 0) {
            $warnings[] = [
                'code' => 'zero_price_items',
                'severity' => 'high',
                'title' => 'Zero-Priced Line Item',
                'message' => "{$zeroItems} line item(s) have a ₦0 unit price. Double-check before sending.",
            ];
        }

        return [
            'has_warnings' => $warnings !== [],
            'warnings' => $warnings,
        ];
    }
}
