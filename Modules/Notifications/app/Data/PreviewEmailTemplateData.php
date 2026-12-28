<?php

namespace Modules\Notifications\Data;

final readonly class PreviewEmailTemplateData
{
    public function __construct(
        public ?string $subject = null,
        public ?string $bodyHtml = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromRequest(array $data): self
    {
        return new self(
            subject: isset($data['subject']) && trim((string) $data['subject']) !== ''
                ? (string) $data['subject']
                : null,
            bodyHtml: isset($data['body_html']) && trim((string) $data['body_html']) !== ''
                ? (string) $data['body_html']
                : null,
        );
    }
}
