<?php

namespace Modules\Subscription\Data;

final readonly class VerifySubscriptionData
{
    public function __construct(
        public string $reference,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromRequest(array $data): self
    {
        return new self(
            reference: trim((string) $data['reference']),
        );
    }
}
