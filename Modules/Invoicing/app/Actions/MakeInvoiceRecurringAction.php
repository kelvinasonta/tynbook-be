<?php

namespace Modules\Invoicing\Actions;

use InvalidArgumentException;
use Modules\Auth\Models\User;
use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Models\RecurringInvoice;
use Modules\Workspace\Models\Business;

class MakeInvoiceRecurringAction
{
    public function __construct(
        private readonly CreateRecurringInvoiceAction $createRecurringInvoice,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(
        Business $business,
        Invoice $invoice,
        User $actor,
        array $validated,
        ?string $ip = null,
    ): RecurringInvoice {
        if ($invoice->document_type !== Invoice::DOC_INVOICE) {
            throw new InvalidArgumentException('Only formal invoices can be converted into recurring schedules.');
        }

        if ($invoice->status === Invoice::STATUS_VOID) {
            throw new InvalidArgumentException('Void invoices cannot be made recurring.');
        }

        $invoice->loadMissing(['customer', 'items']);

        $items = $invoice->items->map(fn ($item) => [
            'catalog_item_id' => $item->catalog_item_id,
            'description' => $item->description,
            'quantity' => (float) $item->quantity,
            'unit_price_kobo' => (int) $item->unit_price_kobo,
            'tax_treatment' => $item->tax_treatment ?? Invoice::TAX_TAXABLE,
            'hsn_sac_code' => $item->hsn_sac_code,
            'discount_kobo' => (int) ($item->discount_kobo ?? 0),
        ])->values()->all();

        if ($items === []) {
            throw new InvalidArgumentException('Invoice must have at least one line item to become recurring.');
        }

        $defaultDueDays = ($invoice->issue_date && $invoice->due_date)
            ? max(1, (int) $invoice->issue_date->diffInDays($invoice->due_date))
            : 14;

        $customerLabel = $invoice->customer?->company_name ?: $invoice->customer?->name ?: $invoice->invoice_number;
        $title = trim((string) ($validated['title'] ?? '')) ?: "{$customerLabel} — Recurring ({$invoice->invoice_number})";

        return $this->createRecurringInvoice->execute($business, $invoice->customer, $actor, [
            'title' => mb_substr($title, 0, 160),
            'template_id' => $invoice->template_id,
            'frequency' => $validated['frequency'],
            'custom_interval_days' => $validated['custom_interval_days'] ?? null,
            'start_date' => $validated['start_date'],
            'end_date' => $validated['end_date'] ?? null,
            'due_days' => $validated['due_days'] ?? $defaultDueDays,
            'auto_send_email' => $validated['auto_send_email'] ?? true,
            'send_reminders' => $validated['send_reminders'] ?? true,
            'vat_rate' => $invoice->vat_rate,
            'wht_rate' => $invoice->wht_rate,
            'wht_category' => $invoice->wht_category,
            'discount_type' => $invoice->discount_type ?? 'none',
            'discount_value' => $invoice->discount_value ?? 0,
            'discount_fixed_kobo' => $invoice->discount_kobo ?? 0,
            'early_discount_enabled' => $invoice->early_discount_enabled ?? false,
            'early_discount_rate' => $invoice->early_discount_rate ?? 0,
            'early_discount_days' => $invoice->early_discount_days ?? 0,
            'late_fee_enabled' => $invoice->late_fee_enabled ?? false,
            'late_fee_type' => $invoice->late_fee_type ?? 'percent',
            'late_fee_value' => $invoice->late_fee_value ?? 0,
            'late_fee_fixed_kobo' => $invoice->late_fee_fixed_kobo ?? 0,
            'late_fee_grace_days' => $invoice->late_fee_grace_days ?? 0,
            'late_fee_max_kobo' => $invoice->late_fee_max_kobo,
            'notes' => $invoice->notes,
            'payment_instructions' => $invoice->payment_instructions,
            'items' => $items,
        ], $ip);
    }
}
