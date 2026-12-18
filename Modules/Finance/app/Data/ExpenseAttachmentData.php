<?php

namespace Modules\Finance\Data;

use Illuminate\Http\UploadedFile;

final readonly class ExpenseAttachmentData
{
    public function __construct(
        public UploadedFile $file,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromRequest(array $data): self
    {
        return new self($data['file']);
    }
}
