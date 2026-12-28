<?php

namespace Modules\Inventory\Data;

final readonly class InventoryPayloadData
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public array $attributes,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromRequest(array $data): self
    {
        return new self($data);
    }
}
