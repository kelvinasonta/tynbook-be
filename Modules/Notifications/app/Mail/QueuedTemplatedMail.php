<?php

namespace Modules\Notifications\Mail;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailables\Headers;

class QueuedTemplatedMail extends DatabaseTemplateMail implements ShouldQueue
{
    /**
     * @param  list<array{bytes: string, filename: string, mime: string}>  $customAttachments
     */
    public function __construct(
        string $emailSubject,
        string $renderedBodyHtml,
        string $brandName = 'TynBook',
        array $customAttachments = [],
        public readonly ?int $emailLogId = null,
    ) {
        parent::__construct($emailSubject, $renderedBodyHtml, $brandName, $customAttachments);
        $this->afterCommit();
    }

    public function headers(): Headers
    {
        if ($this->emailLogId === null) {
            return new Headers;
        }

        return new Headers(
            text: [
                'X-Tynbook-Email-Log-Id' => (string) $this->emailLogId,
            ],
        );
    }
}
