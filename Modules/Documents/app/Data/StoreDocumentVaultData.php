<?php

namespace Modules\Documents\Data;

use Illuminate\Http\UploadedFile;

final readonly class StoreDocumentVaultData
{
    public function __construct(
        public UploadedFile $file,
        public ?string $title = null,
        public ?string $folder = null,
        public ?string $entity_type = null,
        public ?int $entity_id = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromRequest(array $data): self
    {
        return new self(
            file: $data['file'],
            title: isset($data['title']) && trim((string) $data['title']) !== '' ? trim((string) $data['title']) : null,
            folder: isset($data['folder']) && trim((string) $data['folder']) !== '' ? trim((string) $data['folder']) : null,
            entity_type: isset($data['entity_type']) && trim((string) $data['entity_type']) !== '' ? trim((string) $data['entity_type']) : null,
            entity_id: isset($data['entity_id']) ? (int) $data['entity_id'] : null,
        );
    }
}
