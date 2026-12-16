<?php

namespace Modules\Auth\Data;

final readonly class ForgotPasswordData
{
    public function __construct(
        public string $email,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromRequest(array $data): self
    {
        return new self(
            email: strtolower(trim((string) $data['email'])),
        );
    }
}
