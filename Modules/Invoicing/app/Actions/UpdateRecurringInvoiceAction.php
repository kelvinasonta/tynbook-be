<?php

namespace Modules\Invoicing\Actions;

use Modules\Workspace\Models\Business;
use Modules\Invoicing\Models\RecurringInvoice;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Invoicing\Services\RecurringInvoiceService;
use Carbon\Carbon;
use InvalidArgumentException;

class UpdateRecurringInvoiceAction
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
        RecurringInvoice $recurringInvoice,
        User $actor,
        array $validated,
        ?string $ipAddress = null
    ): RecurringInvoice {
        $nextFrequency = $validated['frequency'] ?? $recurringInvoice->frequency;
        if ($nextFrequency === RecurringInvoice::FREQ_CUSTOM) {
            $days = $validated['custom_interval_days'] ?? $recurringInvoice->custom_interval_days;
            if (! $days || (int) $days < 1) {
                throw new InvalidArgumentException('Custom interval days is required when frequency is custom.');
            }
        } elseif (array_key_exists('frequency', $validated)) {
            $validated['custom_interval_days'] = null;
        }

        $effectiveStart = Carbon::parse($validated['start_date'] ?? $recurringInvoice->start_date)->startOfDay();
        if (array_key_exists('end_date', $validated) && $validated['end_date'] !== null) {
            $end = Carbon::parse($validated['end_date'])->startOfDay();
            if ($end->lt($effectiveStart)) {
                throw new InvalidArgumentException('End date must be on or after the start date.');
            }
        }

        $recurringInvoice->update($validated);

        $this->audit->log($business, $actor, 'recurring_invoice.updated', $recurringInvoice, [
            'title' => $recurringInvoice->title,
        ], $ipAddress);

        $fresh = $recurringInvoice->fresh(['customer:id,name,company_name,email,phone', 'template:id,name,type,style']);

        return $this->recurringService->hydrateComputed($fresh);
    }
}
