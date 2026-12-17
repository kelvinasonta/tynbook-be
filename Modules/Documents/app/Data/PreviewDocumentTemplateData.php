<?php

namespace Modules\Documents\Data;

final readonly class PreviewDocumentTemplateData
{
    public function __construct(
        public ?int $invoice_id = null,
        public ?string $email_subject = null,
        public ?string $body_template = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromRequest(array $data): self
    {
        return new self(
            invoice_id: isset($data['invoice_id']) ? (int) $data['invoice_id'] : null,
            email_subject: array_key_exists('email_subject', $data) && $data['email_subject'] !== null
                ? (string) $data['email_subject']
                : null,
            body_template: array_key_exists('body_template', $data) && $data['body_template'] !== null
                ? (string) $data['body_template']
                : null,
        );
    }
}
