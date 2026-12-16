<?php

namespace Modules\Auth\Data;

final readonly class ResetPasswordData
{
    public function __construct(
        public string $email,
        public string $token,
        public string $newpassword,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromRequest(array $data): self
    {
        return new self(
            email: strtolower(trim((string) $data['email'])),
            token: (string) $data['token'],
            newpassword: (string) $data['password'],
        );
    }
}
