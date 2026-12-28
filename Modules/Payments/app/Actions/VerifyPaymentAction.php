<?php

namespace Modules\Payments\Actions;

use Modules\Workspace\Models\Business;
use Modules\Payments\Models\Payment;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Invoicing\Services\InvoiceService;
use Modules\Payments\Services\ReceiptService;

class VerifyPaymentAction
{
    public function __construct(
        private readonly InvoiceService $invoiceService,
        private readonly ReceiptService $receipts,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function execute(
        Business $business,
        Payment $payment,
        User $actor,
        bool $approve,
        ?string $frontendUrl = null,
        ?string $ipAddress = null,
    ): array {
        $updated = $this->invoiceService->verifyPayment($payment, $approve, $actor);

        $confirmation = null;
        if ($approve && $updated->receipt) {
            $confirmation = $this->receipts->dispatchConfirmations(
                $updated->receipt,
                null,
                null,
                null,
                $frontendUrl,
                $actor,
                $ipAddress
            );
        }

        $this->audit->log($business, $actor, $approve ? 'payment.verified' : 'payment.rejected', $updated, [
            'amount_kobo' => $updated->amount_kobo,
            'reference' => $updated->reference,
            'receipt_number' => $updated->receipt?->receipt_number,
            'changes' => [
                'status' => [
                    'from' => Payment::STATUS_PENDING,
                    'to' => $updated->status,
                ],
            ],
        ], $ipAddress);

        $invoice = $updated->invoice;
        if (! $approve) {
            \Modules\Payments\Events\PaymentRejectedEvent::dispatch($business, $updated, $frontendUrl);
        } elseif ($invoice && (int) $invoice->balance_kobo > 0) {
            \Modules\Payments\Events\PartialPaymentRecordedEvent::dispatch($business, $invoice, $updated, $frontendUrl);
        }

        return [
            'payment' => $updated->load('receipt'),
            'receipt' => $confirmation['receipt'] ?? $updated->receipt,
            'confirmations' => $confirmation['results'] ?? null,
        ];
    }
}
