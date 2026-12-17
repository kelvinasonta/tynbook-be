<?php

namespace Modules\Documents\Data;

final readonly class DocumentTemplateData
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public array $attributes,
        public bool $isDefault = false,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromRequest(array $data): self
    {
        $isDefault = (bool) ($data['is_default'] ?? false);
        unset($data['is_default']);

        return new self(
            attributes: $data,
            isDefault: $isDefault,
        );
    }
}
