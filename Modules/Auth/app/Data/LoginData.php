<?php

namespace Modules\Auth\Data;

final readonly class LoginData
{
    public function __construct(
        public string $email,
        public string $password,
        public bool $remember = false,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromRequest(array $data): self
    {
        return new self(
            email: strtolower(trim((string) $data['email'])),
            password: (string) $data['password'],
            remember: (bool) ($data['rememberMe'] ?? $data['remember'] ?? false),
        );
    }
}
