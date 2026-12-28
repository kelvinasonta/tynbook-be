<?php

namespace App\Mail;

use App\Models\ContactSubmission;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Modules\Shared\Services\PlatformBrand;

class ContactSubmissionNotificationMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        public readonly ContactSubmission $submission,
    ) {}

    public function envelope(): Envelope
    {
        $brandName = PlatformBrand::name();

        return new Envelope(
            subject: "[{$brandName} Contact — ".ucfirst($this->submission->topic)."] {$this->submission->subject}",
            replyTo: [new Address($this->submission->email, $this->submission->name)],
        );
    }

    public function content(): Content
    {
        $s = $this->submission;
        $lines = [
            'New contact inquiry received on '.PlatformBrand::name().'.',
            '',
            "Reference: {$s->uuid}",
            "Name: {$s->name}",
            "Email: {$s->email}",
            'Company: '.($s->company_name ?: '—'),
            'Phone: '.($s->phone ?: '—'),
            'Topic: '.ucfirst($s->topic),
            "Subject: {$s->subject}",
            '',
            'Message:',
            $s->message,
        ];

        return new Content(
            htmlString: nl2br(e(implode("\n", $lines))),
        );
    }
}
