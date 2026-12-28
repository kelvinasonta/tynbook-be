<?php

namespace App\Data\Admin;

use App\Http\Requests\Admin\SendAdminMailboxEmailRequest;

readonly class SendAdminMailboxEmailData
{
    public function __construct(
        public ?string $accountId,
        public string $to,
        public ?string $cc,
        public string $subject,
        public string $body,
        public ?string $inReplyTo,
        public ?string $ipAddress = null,
    ) {}

    public static function fromRequest(SendAdminMailboxEmailRequest $request): self
    {
        $validated = $request->validated();

        return new self(
            accountId: $validated['account_id'] ?? null,
            to: (string) $validated['to'],
            cc: $validated['cc'] ?? null,
            subject: (string) $validated['subject'],
            body: (string) $validated['body'],
            inReplyTo: $validated['in_reply_to'] ?? null,
            ipAddress: $request->ip(),
        );
    }
}
