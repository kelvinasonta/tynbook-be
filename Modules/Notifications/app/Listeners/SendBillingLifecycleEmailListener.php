<?php

namespace Modules\Notifications\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Modules\Finance\Events\ExpenseDecidedEvent;
use Modules\Invoicing\Events\InvoiceVoidedEvent;
use Modules\Invoicing\Events\QuoteRespondedEvent;
use Modules\Notifications\Services\EmailTemplateService;
use Modules\Payments\Events\PartialPaymentRecordedEvent;
use Modules\Payments\Events\PaymentRejectedEvent;
use Modules\Payments\Events\TransferProofSubmittedEvent;
use Modules\Shared\Services\Money;
use Modules\Shared\Services\PlatformBrand;

class SendBillingLifecycleEmailListener implements ShouldQueue
{
    public bool $afterCommit = true;

    public function __construct(
        private readonly EmailTemplateService $templates,
    ) {}

    public function handleTransferProofSubmitted(TransferProofSubmittedEvent $event): void
    {
        $invoice = $event->invoice->loadMissing(['customer', 'business.owner']);
        $payment = $event->payment;
        $business = $invoice->business;
        $customer = $invoice->customer;
        $amount = Money::formatCurrency((int) $payment->amount_kobo, $business?->currency ?? 'NGN');

        if ($customer && filter_var($customer->email, FILTER_VALIDATE_EMAIL)) {
            $this->templates->queue(
                toEmail: $customer->email,
                slug: 'payment_proof_submitted',
                variables: [
                    'customer_name' => $customer->name ?? 'Valued Customer',
                    'business_name' => $business?->name ?? PlatformBrand::name(),
                    'invoice_number' => $invoice->invoice_number,
                    'amount' => $amount,
                    'reference' => (string) $payment->reference,
                ],
                businessId: $invoice->business_id,
                recipientName: $customer->name,
            );
        }

        $owner = $business?->owner;
        if ($owner && filter_var($owner->email, FILTER_VALIDATE_EMAIL)) {
            $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');
            $this->templates->queue(
                toEmail: $owner->email,
                slug: 'payment_proof_alert',
                variables: [
                    'recipient_name' => $owner->first_name ?: $owner->name ?: 'there',
                    'customer_name' => $customer?->name ?? ($payment->payer_name ?: 'Customer'),
                    'business_name' => $business->name,
                    'invoice_number' => $invoice->invoice_number,
                    'amount' => $amount,
                    'reference' => (string) $payment->reference,
                    'payments_url' => "{$frontendBase}/org/{$business->uuid}/payments",
                ],
                businessId: $business->id,
                userId: $owner->id,
                recipientName: $owner->name,
            );
        }
    }

    public function handlePaymentRejected(PaymentRejectedEvent $event): void
    {
        $payment = $event->payment->loadMissing(['invoice.customer', 'customer']);
        $invoice = $payment->invoice;
        $customer = $invoice?->customer ?? $payment->customer;
        if (! $customer || ! filter_var($customer->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $baseUrl = rtrim($event->frontendUrl ?: (string) config('app.frontend_url', 'http://localhost:5173'), '/');
        $paymentLink = $invoice?->public_token ? "{$baseUrl}/i/{$invoice->public_token}" : $baseUrl;

        $this->templates->queue(
            toEmail: $customer->email,
            slug: 'payment_failed_or_rejected',
            variables: [
                'customer_name' => $customer->name ?? 'Valued Customer',
                'business_name' => $event->business->name,
                'invoice_number' => $invoice?->invoice_number ?? '—',
                'amount' => Money::formatCurrency((int) $payment->amount_kobo, $event->business->currency ?? 'NGN'),
                'reference' => (string) $payment->reference,
                'reason' => 'The submitted bank transfer proof could not be verified.',
                'payment_link' => $paymentLink,
            ],
            businessId: $event->business->id,
            recipientName: $customer->name,
        );
    }

    public function handlePartialPaymentRecorded(PartialPaymentRecordedEvent $event): void
    {
        $invoice = $event->invoice->loadMissing('customer');
        $customer = $invoice->customer;
        if (! $customer || ! filter_var($customer->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $baseUrl = rtrim($event->frontendUrl ?: (string) config('app.frontend_url', 'http://localhost:5173'), '/');
        $paymentLink = $invoice->public_token ? "{$baseUrl}/i/{$invoice->public_token}" : $baseUrl;

        $this->templates->queue(
            toEmail: $customer->email,
            slug: 'partial_payment_received',
            variables: [
                'customer_name' => $customer->name ?? 'Valued Customer',
                'business_name' => $event->business->name,
                'invoice_number' => $invoice->invoice_number,
                'amount_paid' => Money::formatCurrency((int) $event->payment->amount_kobo, $event->business->currency ?? 'NGN'),
                'balance_due' => Money::formatCurrency((int) $invoice->balance_kobo, $event->business->currency ?? 'NGN'),
                'due_date' => $invoice->due_date?->format('d M Y') ?? '—',
                'payment_link' => $paymentLink,
            ],
            businessId: $event->business->id,
            recipientName: $customer->name,
        );
    }

    public function handleInvoiceVoided(InvoiceVoidedEvent $event): void
    {
        $invoice = $event->invoice->loadMissing('customer');
        $customer = $invoice->customer;
        if (! $customer || ! filter_var($customer->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $this->templates->queue(
            toEmail: $customer->email,
            slug: 'invoice_voided',
            variables: [
                'customer_name' => $customer->name ?? 'Valued Customer',
                'business_name' => $event->business->name,
                'invoice_number' => $invoice->invoice_number,
                'amount' => Money::formatCurrency((int) $invoice->total_kobo, $event->business->currency ?? 'NGN'),
                'reason' => "Voided by {$event->actor->name}",
            ],
            businessId: $event->business->id,
            recipientName: $customer->name,
        );
    }

    public function handleQuoteResponded(QuoteRespondedEvent $event): void
    {
        $owner = $event->business->owner;
        if (! $owner || $owner->id === $event->actor->id || ! filter_var($owner->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');

        $this->templates->queue(
            toEmail: $owner->email,
            slug: 'quote_responded',
            variables: [
                'owner_name' => $owner->first_name ?: $owner->name ?: 'there',
                'customer_name' => $event->quote->customer?->name ?? 'Client',
                'business_name' => $event->business->name,
                'quote_number' => $event->quote->invoice_number,
                'amount' => Money::formatCurrency((int) $event->quote->net_payable_kobo, $event->business->currency ?? 'NGN'),
                'decision' => $event->decision,
                'note' => $event->note,
                'quote_url' => "{$frontendBase}/org/{$event->business->uuid}/quotes",
            ],
            businessId: $event->business->id,
            userId: $owner->id,
            recipientName: $owner->name,
        );
    }

    public function handleExpenseDecided(ExpenseDecidedEvent $event): void
    {
        $requester = $event->requester;
        if (! filter_var($requester->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $isBill = $event->entryType === 'bill';
        $targetRoute = $isBill ? '/bills' : '/expenses';
        $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');

        $this->templates->queue(
            toEmail: $requester->email,
            slug: 'expense_decided',
            variables: [
                'requester_name' => $requester->first_name ?: $requester->name ?: 'there',
                'decider_name' => $event->actor->name,
                'business_name' => $event->business->name,
                'expense_title' => "{$event->expenseNumber} ({$event->expenseTitle})",
                'amount' => Money::formatCurrency($event->amountKobo, $event->business->currency ?? 'NGN'),
                'decision' => $event->decision,
                'note' => $event->decisionNote ? "Note: {$event->decisionNote}" : 'No additional notes.',
                'finance_url' => "{$frontendBase}/org/{$event->business->uuid}{$targetRoute}",
            ],
            businessId: $event->business->id,
            userId: $requester->id,
            recipientName: $requester->name,
        );
    }
}
