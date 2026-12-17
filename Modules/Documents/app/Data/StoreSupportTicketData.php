<?php

namespace Modules\Documents\Data;

final readonly class StoreSupportTicketData
{
    public function __construct(
        public string $subject,
        public string $category,
        public string $priority,
        public string $message,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromRequest(array $data): self
    {
        return new self(
            subject: trim((string) $data['subject']),
            category: isset($data['category']) && trim((string) $data['category']) !== ''
                ? trim((string) $data['category'])
                : 'general',
            priority: isset($data['priority']) && trim((string) $data['priority']) !== ''
                ? strtolower(trim((string) $data['priority']))
                : 'normal',
            message: trim((string) $data['message']),
        );
    }
}
