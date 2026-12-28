<?php

namespace Modules\Notifications\Mail;

use Modules\Payments\Models\Receipt;
use Modules\Notifications\Services\EmailTemplateService;
use Modules\Shared\Services\Money;
use Modules\Shared\Services\PlatformBrand;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ReceiptEmailMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Receipt $receipt,
        public readonly string $emailSubject,
        public readonly string $safeHtmlBody,
        public readonly string $receiptUrl,
        public readonly string $pdfBytes,
        public readonly string $pdfFilename,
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
                'brandName' => $this->receipt->business?->name ?? PlatformBrand::name(),
            ],
        );
    }

    /**
     * @return array{subject: string, body_html: string}
     */
    private function renderedTemplate(): array
    {
        return app(EmailTemplateService::class)->render('receipt_confirmed', [
            'customer_name' => $this->receipt->customer?->name ?? 'Valued Customer',
            'business_name' => $this->receipt->business?->name ?? PlatformBrand::name(),
            'receipt_number' => $this->receipt->receipt_number,
            'invoice_number' => $this->receipt->invoice?->invoice_number ?? '—',
            'amount' => Money::formatNaira((int) ($this->receipt->amount_paid_kobo ?? $this->receipt->payment?->amount_kobo ?? 0)),
            'receipt_link' => $this->receiptUrl,
        ], $this->receipt->business_id);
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
