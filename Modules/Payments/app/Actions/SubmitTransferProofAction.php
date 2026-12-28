<?php

namespace Modules\Payments\Actions;

use Modules\Invoicing\Models\Invoice;
use Modules\Invoicing\Services\InvoiceService;
use Modules\Payments\Events\TransferProofSubmittedEvent;
use Modules\Payments\Models\Payment;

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
        $payment = $this->invoiceService->recordPayment(
            $invoice,
            [
                ...$validated,
                'method' => 'bank_transfer',
            ],
            Payment::STATUS_PENDING
        );

        TransferProofSubmittedEvent::dispatch($invoice, $payment);

        return $payment;
    }
}
