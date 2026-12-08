<?php

namespace Modules\Payments\Actions;

use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Invoicing\Services\InvoiceService;

class SubmitTransferProofAction
{
    public function __construct(
        private readonly InvoiceService $invoiceService,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(Invoice $invoice, array $validated): Payment
    {
        return $this->invoiceService->recordPayment(
            $invoice,
            [
                ...$validated,
                'method' => 'bank_transfer',
            ],
            Payment::STATUS_PENDING
        );
    }
}
