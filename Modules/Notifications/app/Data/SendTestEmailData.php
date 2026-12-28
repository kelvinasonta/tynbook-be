<?php

namespace Modules\Notifications\Data;

final readonly class SendTestEmailData
{
    public function __construct(
        public ?string $recipientEmail = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromRequest(array $data): self
    {
        return new self(
            recipientEmail: isset($data['recipient_email']) && trim((string) $data['recipient_email']) !== ''
                ? trim((string) $data['recipient_email'])
                : null,
        );
    }
}
