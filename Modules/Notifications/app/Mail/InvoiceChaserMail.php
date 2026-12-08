<?php

namespace Modules\Notifications\Mail;

use Modules\Invoicing\Models\Invoice;
use Modules\Notifications\Services\EmailTemplateService;
use Modules\Shared\Services\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class InvoiceChaserMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Invoice $invoice,
        public readonly string $messageBody,
        public readonly string $paymentLink,
    ) {}

    public function envelope(): Envelope
    {
        $rendered = $this->renderedTemplate();

        return new Envelope(
            subject: $rendered['subject'],
        );
    }

    public function content(): Content
    {
        $rendered = $this->renderedTemplate();

        return new Content(
            view: 'emails.db-layout',
            with: [
                'emailSubject' => $rendered['subject'],
                'renderedBodyHtml' => $rendered['body_html'],
                'brandName' => $this->invoice->business?->name ?? 'CollectNG',
            ],
        );
    }

    /**
     * @return array{subject: string, body_html: string}
     */
    private function renderedTemplate(): array
    {
        $daysOverdue = $this->invoice->due_date && $this->invoice->due_date->isPast()
            ? (int) $this->invoice->due_date->diffInDays(now())
            : 0;

        return app(EmailTemplateService::class)->render('invoice_chaser', [
            'customer_name' => $this->invoice->customer?->name ?? 'Valued Customer',
            'business_name' => $this->invoice->business?->name ?? 'CollectNG',
            'invoice_number' => $this->invoice->invoice_number,
            'amount' => Money::formatNaira($this->invoice->balance_kobo),
            'due_date' => $this->invoice->due_date?->format('d M Y') ?? '—',
            'days_overdue' => $daysOverdue,
            'payment_link' => $this->paymentLink,
        ], $this->invoice->business_id);
    }
}
