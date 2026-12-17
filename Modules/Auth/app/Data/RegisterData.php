<?php

namespace Modules\Auth\Data;

class RegisterData
{
    public function __construct(
        public readonly string $first_name,
        public readonly string $last_name,
        public readonly string $email,
        public readonly string $business_name,
        public readonly string $phone,
        public readonly string $currency,
        public readonly ?string $timezone,
        public readonly string $password,
    ) {}

    public static function fromArray(array $data): self
    {
        $fullName = trim((string) ($data['name'] ?? ''));
        $firstName = trim((string) ($data['first_name'] ?? ''));
        $lastName = trim((string) ($data['last_name'] ?? ''));

        if ($firstName === '' && $fullName !== '') {
            $parts = preg_split('/\s+/', $fullName, 2) ?: [$fullName];
            $firstName = trim((string) ($parts[0] ?? ''));
            if ($lastName === '') {
                $lastName = trim((string) ($parts[1] ?? ''));
            }
        }

        return new self(
            first_name: $firstName,
            last_name: $lastName,
            email: trim(strtolower((string) $data['email'])),
            business_name: trim((string) $data['business_name']),
            phone: trim((string) ($data['phone'] ?? '')),
            currency: trim((string) ($data['currency'] ?? 'NGN')) ?: 'NGN',
            timezone: trim((string) ($data['timezone'] ?? 'Africa/Lagos')) ?: 'Africa/Lagos',
            password: (string) $data['password']
        );
    }

    public function toArray(): array
    {
        return [
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'email' => $this->email,
            'business_name' => $this->business_name,
            'phone' => $this->phone,
            'currency' => $this->currency,
            'timezone' => $this->timezone,
            'password' => $this->password,
        ];
    }
}
