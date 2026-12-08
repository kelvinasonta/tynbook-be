<?php

namespace Modules\Finance\Actions;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Shared\Models\Tenant\IncomeEntry;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Finance\Services\FinanceOsService;
use Modules\Notifications\Services\InAppNotificationService;
use Illuminate\Support\Facades\DB;

class RecordIncomeAction
{
    public function __construct(
        private readonly FinanceOsService $financeOs,
        private readonly InAppNotificationService $notifications,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Business $business, User $actor, array $validated, ?string $ipAddress = null): IncomeEntry
    {
        if (! empty($validated['customer_id'])) {
            $exists = Customer::where('business_id', $business->id)
                ->whereKey((int) $validated['customer_id'])
                ->exists();
            abort_if(! $exists, 404, 'Customer not found in this organization.');
        }

        if (! empty($validated['invoice_id'])) {
            $exists = Invoice::where('business_id', $business->id)
                ->whereKey((int) $validated['invoice_id'])
                ->exists();
            abort_if(! $exists, 404, 'Invoice not found in this organization.');
        }

        /** @var IncomeEntry $entry */
        $entry = DB::connection('tenant')->transaction(function () use ($validated, $actor): IncomeEntry {
            $reference = $this->financeOs->nextSequenceNumber('INC', IncomeEntry::class, 'reference');

            return IncomeEntry::create([
                'reference' => $reference,
                'title' => $validated['title'],
                'source' => $validated['source'] ?? 'sales',
                'customer_id' => $validated['customer_id'] ?? null,
                'invoice_id' => $validated['invoice_id'] ?? null,
                'amount_kobo' => (int) $validated['amount_kobo'],
                'received_date' => $validated['received_date'],
                'payment_method' => $validated['payment_method'] ?? 'bank_transfer',
                'status' => 'recorded',
                'created_by' => $actor->id,
                'notes' => $validated['notes'] ?? null,
            ]);
        });

        $this->notifications->pulse($business, 'income.recorded', [
            'income_id' => $entry->id,
            'reference' => $entry->reference,
            'title' => $entry->title,
            'amount_kobo' => $entry->amount_kobo,
        ]);

        $this->audit->log($business, $actor, 'income.recorded', $entry, [
            'reference' => $entry->reference,
            'amount_kobo' => $entry->amount_kobo,
            'source' => $entry->source,
        ], $ipAddress);

        return $entry;
    }
}
