<?php

namespace Modules\Invoicing\Actions;

use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Invoicing\Services\InvoiceService;

class CreateQuoteAction
{
    public function __construct(
        private readonly InvoiceService $invoiceService,
        private readonly AuditLogger $audit,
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
    ): Invoice {
        $quote = $this->invoiceService->create($business, $customer, $validated);

        $this->audit->log($business, $actor, 'quote.created', $quote, [
            'document_type' => $quote->document_type,
            'invoice_number' => $quote->invoice_number,
            'net_payable_kobo' => $quote->net_payable_kobo,
        ], $ipAddress);

        return $quote;
    }
}
