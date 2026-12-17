<?php

namespace Modules\Payments\Data;

use Illuminate\Http\UploadedFile;

final readonly class ParseBankTransferData
{
    public function __construct(
        public ?UploadedFile $statement_csv = null,
        public ?string $alerts_text = null,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public static function fromRequest(array $validated, ?UploadedFile $csvFile = null): self
    {
        $alerts = isset($validated['alerts_text']) ? (string) $validated['alerts_text'] : null;

        return new self(
            statement_csv: $csvFile,
            alerts_text: $alerts !== '' ? $alerts : null,
        );
    }
}
