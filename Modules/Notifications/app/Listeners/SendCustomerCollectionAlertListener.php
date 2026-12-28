<?php

namespace Modules\Notifications\Listeners;

use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Support\Facades\Mail;
use Modules\Invoicing\Events\PromiseToPayBroken;
use Modules\Invoicing\Events\PromiseToPayRecorded;
use Modules\Notifications\Services\InAppNotificationService;
use Modules\Notifications\Services\MetaCloudApiClient;
use Modules\Payments\Events\WhatsAppTransferProofReceived;
use Modules\Shared\Services\Money;
use Throwable;

class SendCustomerCollectionAlertListener implements ShouldQueueAfterCommit
{
    public function __construct(
        private readonly InAppNotificationService $inApp,
        private readonly MetaCloudApiClient $metaClient,
    ) {}

    public function handlePromiseRecorded(PromiseToPayRecorded $event): void
    {
        $business = $event->business;
        $invoice = $event->invoice->loadMissing('customer');
        $customerName = $invoice->customer?->company_name ?: ($invoice->customer?->name ?? 'Customer');
        $formattedDate = Carbon::parse($event->promisedDate)->format('M j, Y');
        $amount = Money::formatNaira((int) $invoice->balance_kobo);

        $this->inApp->notify(
            business: $business,
            type: 'chaser.promise_recorded',
            title: "Promise to pay: {$invoice->invoice_number}",
            body: "{$customerName} promised to pay {$amount} on {$formattedDate}. Reminders paused automatically.",
            severity: 'info',
            actionUrl: "/org/{$business->uuid}/chasers",
            entityType: 'invoice',
            entityId: $invoice->id,
            metadata: [
                'invoice_number' => $invoice->invoice_number,
                'promised_pay_date' => $event->promisedDate,
            ],
        );
    }

    public function handlePromiseBroken(PromiseToPayBroken $event): void
    {
        $business = $event->business->loadMissing('owner');
        $invoice = $event->invoice->loadMissing('customer');
        $customerName = $invoice->customer?->company_name ?: ($invoice->customer?->name ?? 'Customer');
        $amount = Money::formatNaira((int) $invoice->balance_kobo);
        $promisedDate = $invoice->promised_pay_date?->format('M j, Y') ?? '—';

        $this->inApp->notify(
            business: $business,
            type: 'chaser.promise_broken',
            title: "Broken payment promise: {$invoice->invoice_number}",
            body: "{$customerName} missed their promised payment date ({$promisedDate}) for {$amount}. Automated follow-ups resumed.",
            severity: 'warning',
            actionUrl: "/org/{$business->uuid}/invoices/{$invoice->uuid}",
            entityType: 'invoice',
            entityId: $invoice->id,
            metadata: [
                'invoice_number' => $invoice->invoice_number,
                'promised_pay_date' => $invoice->promised_pay_date?->toDateString(),
            ],
        );

        $owner = $business->owner;
        if ($owner?->whatsapp_phone && $owner->whatsapp_verified_at) {
            $this->metaClient->sendText(
                business: $business,
                toPhone: $owner->whatsapp_phone,
                body: "Alert ({$business->name}): {$customerName} missed their promised payment date ({$promisedDate}) for Invoice *{$invoice->invoice_number}* ({$amount}). Automated reminders have resumed.",
                dispatchType: 'chaser',
                relatedType: 'invoice',
                relatedId: $invoice->id,
            );
        }

        if ($owner && filter_var((string) $owner->email, FILTER_VALIDATE_EMAIL)) {
            try {
                Mail::raw(
                    "{$customerName} missed their promised payment date ({$promisedDate}) for Invoice {$invoice->invoice_number} ({$amount}) in {$business->name}. Automated reminders have resumed.",
                    function ($mail) use ($owner, $invoice, $business): void {
                        $mail->to($owner->email)
                            ->subject("[{$business->name}] Broken Promise to Pay — {$invoice->invoice_number}");
                    }
                );
            } catch (Throwable) {
                // Graceful when mail transport is unavailable
            }
        }
    }

    public function handleTransferProofReceived(WhatsAppTransferProofReceived $event): void
    {
        $business = $event->business->loadMissing('owner');
        $invoice = $event->invoice->loadMissing('customer');
        $payment = $event->payment;
        $customerName = $invoice->customer?->company_name ?: ($invoice->customer?->name ?? 'Customer');
        $amount = Money::formatNaira((int) $payment->amount_kobo);

        $body = $event->vaultQuotaExceeded
            ? "{$customerName} sent a WhatsApp transfer proof for {$invoice->invoice_number} ({$amount}), but your Document Vault quota is full so the receipt image could not be archived."
            : "{$customerName} uploaded a bank transfer receipt via WhatsApp for {$invoice->invoice_number} ({$amount}). Review and confirm payment.";

        $this->inApp->notify(
            business: $business,
            type: 'payment.whatsapp_proof_received',
            title: "WhatsApp receipt uploaded: {$invoice->invoice_number}",
            body: $body,
            severity: $event->vaultQuotaExceeded ? 'warning' : 'success',
            actionUrl: "/org/{$business->uuid}/payments",
            entityType: 'payment',
            entityId: $payment->id,
            metadata: [
                'invoice_number' => $invoice->invoice_number,
                'payment_id' => $payment->id,
                'document_uuid' => $event->documentUuid,
                'vault_quota_exceeded' => $event->vaultQuotaExceeded,
            ],
        );
    }
}
