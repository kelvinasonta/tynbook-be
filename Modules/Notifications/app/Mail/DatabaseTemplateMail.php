<?php

namespace Modules\Notifications\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Modules\Shared\Services\PlatformBrand;

class DatabaseTemplateMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  list<array{bytes: string, filename: string, mime: string}>  $customAttachments
     */
    public function __construct(
        public readonly string $emailSubject,
        public readonly string $renderedBodyHtml,
        public readonly string $brandName = '',
        public readonly array $customAttachments = [],
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->emailSubject,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.db-layout',
            with: [
                'emailSubject' => $this->emailSubject,
                'renderedBodyHtml' => $this->renderedBodyHtml,
                'brandName' => $this->brandName !== '' ? $this->brandName : PlatformBrand::name(),
            ],
        );
    }

    /**
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        return array_map(
            fn (array $att): Attachment => Attachment::fromData(fn () => $att['bytes'], $att['filename'])
                ->withMime($att['mime']),
            $this->customAttachments
        );
    }
}
