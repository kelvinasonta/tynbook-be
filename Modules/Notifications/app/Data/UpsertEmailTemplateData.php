<?php

namespace Modules\Notifications\Data;

final readonly class UpsertEmailTemplateData
{
    public function __construct(
        public ?string $name,
        public string $subject,
        public string $bodyHtml,
        public bool $isActive = true,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromRequest(array $data): self
    {
        return new self(
            name: isset($data['name']) && trim((string) $data['name']) !== ''
                ? trim((string) $data['name'])
                : null,
            subject: (string) $data['subject'],
            bodyHtml: (string) $data['body_html'],
            isActive: (bool) ($data['is_active'] ?? true),
        );
    }
}
