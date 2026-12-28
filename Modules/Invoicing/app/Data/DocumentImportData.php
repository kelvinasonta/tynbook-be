<?php

namespace Modules\Invoicing\Data;

use Illuminate\Http\UploadedFile;
use Modules\Invoicing\Http\Requests\ImportDocumentFileRequest;
use Modules\Invoicing\Http\Requests\InspectDocumentImportRequest;

readonly class DocumentImportData
{
    /**
     * @param  array<string, mixed>|null  $fieldMap
     */
    public function __construct(
        public UploadedFile $file,
        public string $encoding = 'auto',
        public ?string $sheet = null,
        public ?array $fieldMap = null,
        public ?string $ipAddress = null,
    ) {}

    public static function fromInspectRequest(InspectDocumentImportRequest $request): self
    {
        $validated = $request->validated();

        return new self(
            file: $request->file('file'),
            encoding: (string) ($validated['encoding'] ?? 'auto'),
            sheet: isset($validated['sheet']) ? (string) $validated['sheet'] : null,
            fieldMap: null,
            ipAddress: $request->ip(),
        );
    }

    public static function fromImportRequest(ImportDocumentFileRequest $request): self
    {
        $validated = $request->validated();
        $rawMap = $validated['field_map'] ?? null;
        $fieldMap = is_string($rawMap) && $rawMap !== '' ? json_decode($rawMap, true) : null;

        return new self(
            file: $request->file('file'),
            encoding: (string) ($validated['encoding'] ?? 'auto'),
            sheet: isset($validated['sheet']) ? (string) $validated['sheet'] : null,
            fieldMap: is_array($fieldMap) ? $fieldMap : null,
            ipAddress: $request->ip(),
        );
    }
}
