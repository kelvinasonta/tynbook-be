<?php

namespace Modules\Invoicing\Actions;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\RecurringInvoice;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Invoicing\Services\RecurringInvoiceService;
use Carbon\Carbon;

class CreateRecurringInvoiceAction
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly RecurringInvoiceService $recurringService,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(
        Business $business,
        Customer $customer,
        User $actor,
        array $validated,
        ?string $ipAddress = null
    ): RecurringInvoice {
        $defaultVat = $business->vat_registered === false ? 0.0 : (float) $business->default_vat_rate;
        $defaultWht = $business->wht_agent === false ? 0.0 : (float) $business->default_wht_rate;
        $startDate = Carbon::parse($validated['start_date'])->toDateString();

        $schedule = $business->recurringInvoices()->create([
            'customer_id' => $customer->id,
            'template_id' => $validated['template_id'] ?? null,
            'created_by' => $actor->id,
            'title' => trim($validated['title']),
            'frequency' => $validated['frequency'],
            'custom_interval_days' => $validated['frequency'] === RecurringInvoice::FREQ_CUSTOM
                ? (int) $validated['custom_interval_days']
                : null,
            'start_date' => $startDate,
            'end_date' => ! empty($validated['end_date']) ? Carbon::parse($validated['end_date'])->toDateString() : null,
            'next_billing_date' => $startDate,
            'due_days' => (int) ($validated['due_days'] ?? max(1, (int) ($customer->payment_terms_days ?? 14))),
            'status' => RecurringInvoice::STATUS_ACTIVE,
            'auto_send_email' => array_key_exists('auto_send_email', $validated) ? (bool) $validated['auto_send_email'] : true,
            'send_reminders' => array_key_exists('send_reminders', $validated) ? (bool) $validated['send_reminders'] : true,
            'vat_rate' => array_key_exists('vat_rate', $validated) && $validated['vat_rate'] !== null
                ? (float) $validated['vat_rate']
                : $defaultVat,
            'wht_rate' => array_key_exists('wht_rate', $validated) && $validated['wht_rate'] !== null
                ? (float) $validated['wht_rate']
                : $defaultWht,
            'wht_category' => $validated['wht_category'] ?? null,
            'discount_type' => $validated['discount_type'] ?? 'none',
            'discount_value' => (float) ($validated['discount_value'] ?? 0),
            'discount_fixed_kobo' => (int) ($validated['discount_fixed_kobo'] ?? 0),
            'early_discount_enabled' => (bool) ($validated['early_discount_enabled'] ?? false),
            'early_discount_rate' => (float) ($validated['early_discount_rate'] ?? 0),
            'early_discount_days' => (int) ($validated['early_discount_days'] ?? 0),
            'late_fee_enabled' => (bool) ($validated['late_fee_enabled'] ?? false),
            'late_fee_type' => $validated['late_fee_type'] ?? 'percent',
            'late_fee_value' => (float) ($validated['late_fee_value'] ?? 0),
            'late_fee_fixed_kobo' => (int) ($validated['late_fee_fixed_kobo'] ?? 0),
            'late_fee_grace_days' => (int) ($validated['late_fee_grace_days'] ?? 0),
            'late_fee_max_kobo' => $validated['late_fee_max_kobo'] ?? null,
            'items' => $validated['items'],
            'notes' => $validated['notes'] ?? null,
            'payment_instructions' => $validated['payment_instructions'] ?? null,
            'generated_count' => 0,
        ]);

        $this->audit->log($business, $actor, 'recurring_invoice.created', $schedule, [
            'title' => $schedule->title,
            'customer_id' => $schedule->customer_id,
            'frequency' => $schedule->frequency,
            'start_date' => $startDate,
        ], $ipAddress);

        $schedule->load(['customer:id,name,company_name,email,phone', 'template:id,name,type,style']);

        return $this->recurringService->hydrateComputed($schedule);
    }
}
