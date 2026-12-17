<?php

namespace Modules\Payments\Data;

final readonly class ApplyBankTransferMatchesData
{
    /**
     * @param  array<int, array<string, mixed>>  $matches
     */
    public function __construct(
        public array $matches,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public static function fromRequest(array $validated): self
    {
        return new self(
            matches: array_values((array) ($validated['matches'] ?? [])),
        );
    }
}
