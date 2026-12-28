<?php

namespace Modules\Notifications\Mail;

use Modules\Invoicing\Models\Invoice;
use Modules\Notifications\Services\EmailTemplateService;
use Modules\Shared\Services\Money;
use Modules\Shared\Services\PlatformBrand;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class InvoiceEmailMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, mixed>  $extraVariables
     */
    public function __construct(
        public readonly Invoice $invoice,
        public readonly string $emailSubject,
        public readonly string $safeHtmlBody,
        public readonly string $pdfBytes,
        public readonly string $pdfFilename,
        public readonly string $templateSlug = 'invoice_issued',
        public readonly array $extraVariables = [],
    ) {}

    public function envelope(): Envelope
    {
        $subject = trim($this->emailSubject) !== ''
            ? $this->emailSubject
            : $this->renderedTemplate()['subject'];

        return new Envelope(
            subject: $subject,
        );
    }

    public function content(): Content
    {
        $rendered = $this->renderedTemplate();

        return new Content(
            view: 'emails.db-layout',
            with: [
                'emailSubject' => trim($this->emailSubject) !== '' ? $this->emailSubject : $rendered['subject'],
                'renderedBodyHtml' => $rendered['body_html'],
                'brandName' => $this->invoice->business?->name ?? PlatformBrand::name(),
            ],
        );
    }

    /**
     * @return array{subject: string, body_html: string}
     */
    private function renderedTemplate(): array
    {
        $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');
        $paymentLink = $this->invoice->public_token
            ? "{$frontendBase}/i/{$this->invoice->public_token}"
            : $frontendBase;

        return app(EmailTemplateService::class)->render($this->templateSlug, array_merge([
            'customer_name' => $this->invoice->customer?->name ?? 'Valued Customer',
            'business_name' => $this->invoice->business?->name ?? PlatformBrand::name(),
            'invoice_number' => $this->invoice->invoice_number,
            'quote_number' => $this->invoice->invoice_number,
            'amount' => Money::formatNaira($this->invoice->total_kobo),
            'due_date' => $this->invoice->due_date?->format('d M Y') ?? '—',
            'valid_until' => $this->invoice->valid_until?->format('d M Y') ?? $this->invoice->due_date?->format('d M Y') ?? '—',
            'payment_link' => $paymentLink,
            'quote_link' => $paymentLink,
            'custom_message' => $this->safeHtmlBody,
        ], $this->extraVariables), $this->invoice->business_id, rawKeys: ['custom_message']);
    }

    /**
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        return [
            Attachment::fromData(fn () => $this->pdfBytes, $this->pdfFilename)
                ->withMime('application/pdf'),
        ];
    }
}
