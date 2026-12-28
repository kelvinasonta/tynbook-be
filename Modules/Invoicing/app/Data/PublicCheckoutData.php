<?php

namespace Modules\Invoicing\Data;

final readonly class PublicCheckoutData
{
    public function __construct(
        public ?string $provider = null,
        public ?string $email = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromRequest(array $data): self
    {
        return new self(
            provider: isset($data['provider']) && trim((string) $data['provider']) !== ''
                ? strtolower(trim((string) $data['provider']))
                : null,
            email: isset($data['email']) && trim((string) $data['email']) !== ''
                ? trim((string) $data['email'])
                : null,
        );
    }
}
