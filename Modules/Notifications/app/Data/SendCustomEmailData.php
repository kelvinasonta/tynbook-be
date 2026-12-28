<?php

namespace Modules\Notifications\Data;

final readonly class SendCustomEmailData
{
    /**
     * @param  list<string>  $customerIds
     * @param  list<string>  $recipientEmails
     */
    public function __construct(
        public string $type,
        public string $audience,
        public ?string $customerId,
        public array $customerIds,
        public ?string $recipientEmail,
        public ?string $recipientName,
        public array $recipientEmails,
        public string $subject,
        public string $message,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromRequest(array $data): self
    {
        $type = (string) $data['type'];

        return new self(
            type: $type,
            audience: (string) ($data['audience'] ?? ($type === 'personal' ? 'custom_email' : 'all_customers')),
            customerId: isset($data['customer_id']) && trim((string) $data['customer_id']) !== ''
                ? trim((string) $data['customer_id'])
                : null,
            customerIds: array_values(array_filter(array_map('strval', (array) ($data['customer_ids'] ?? [])))),
            recipientEmail: isset($data['recipient_email']) && trim((string) $data['recipient_email']) !== ''
                ? trim((string) $data['recipient_email'])
                : null,
            recipientName: isset($data['recipient_name']) && trim((string) $data['recipient_name']) !== ''
                ? trim((string) $data['recipient_name'])
                : null,
            recipientEmails: array_values(array_filter(array_map('strval', (array) ($data['recipient_emails'] ?? [])))),
            subject: (string) $data['subject'],
            message: (string) $data['message'],
        );
    }
}
