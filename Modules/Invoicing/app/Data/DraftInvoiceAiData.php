<?php

namespace Modules\Invoicing\Data;

final readonly class DraftInvoiceAiData
{
    public function __construct(
        public string $prompt,
        public ?string $documentType = null,
        public ?string $timezone = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromRequest(array $data): self
    {
        return new self(
            prompt: trim((string) $data['prompt']),
            documentType: isset($data['document_type']) && trim((string) $data['document_type']) !== ''
                ? trim((string) $data['document_type'])
                : null,
            timezone: isset($data['timezone']) && trim((string) $data['timezone']) !== ''
                ? trim((string) $data['timezone'])
                : null,
        );
    }
}
