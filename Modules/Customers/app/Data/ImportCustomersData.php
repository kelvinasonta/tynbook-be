<?php

namespace Modules\Customers\Data;

use Illuminate\Http\UploadedFile;

final readonly class ImportCustomersData
{
    /**
     * @param  array<string, string>|null  $fieldMap
     */
    public function __construct(
        public UploadedFile $file,
        public string $encoding = 'auto',
        public string $duplicateMode = 'skip',
        public ?array $fieldMap = null,
        public ?string $sheet = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromRequest(UploadedFile $file, array $data): self
    {
        $rawMap = $data['field_map'] ?? null;
        $decodedMap = is_string($rawMap) && $rawMap !== '' ? json_decode($rawMap, true) : null;

        return new self(
            file: $file,
            encoding: (string) ($data['encoding'] ?? 'auto'),
            duplicateMode: (string) ($data['duplicate_mode'] ?? 'skip'),
            fieldMap: is_array($decodedMap) ? $decodedMap : null,
            sheet: isset($data['sheet']) && trim((string) $data['sheet']) !== '' ? (string) $data['sheet'] : null,
        );
    }
}
