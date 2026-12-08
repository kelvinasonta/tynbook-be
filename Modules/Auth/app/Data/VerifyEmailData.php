<?php

namespace Modules\Auth\Data;

class VerifyEmailData
{
    public function __construct(
        public readonly string $email,
        public readonly ?string $code = null,
        public readonly ?string $token = null,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            email: strtolower(trim((string) $data['email'])),
            code: isset($data['code']) ? trim((string) $data['code']) : null,
            token: isset($data['token']) ? trim((string) $data['token']) : null,
        );
    }
}
