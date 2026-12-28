<?php

namespace App\Mail;

use App\Models\ContactSubmission;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Modules\Shared\Services\PlatformBrand;

class ContactReplyMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        public readonly ContactSubmission $submission,
        public readonly string $replySubject,
        public readonly string $replyBody,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->replySubject,
        );
    }

    public function content(): Content
    {
        $brandName = PlatformBrand::name();
        $footer = "\n\n--\n{$brandName} Support Team\nReference: {$this->submission->uuid}";

        return new Content(
            htmlString: nl2br(e($this->replyBody.$footer)),
        );
    }
}
