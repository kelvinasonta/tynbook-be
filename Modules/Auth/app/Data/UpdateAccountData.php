<?php

namespace Modules\Auth\Data;

use Modules\Auth\Http\Requests\UpdateAccountRequest;

readonly class UpdateAccountData
{
    public function __construct(
        public ?string $firstName = null,
        public ?string $lastName = null,
        public ?string $name = null,
        public ?string $timezone = null,
    ) {}

    public static function fromRequest(UpdateAccountRequest $request): self
    {
        $validated = $request->validated();

        return new self(
            firstName: array_key_exists('first_name', $validated) ? ($validated['first_name'] !== null ? (string) $validated['first_name'] : null) : null,
            lastName: array_key_exists('last_name', $validated) ? ($validated['last_name'] !== null ? (string) $validated['last_name'] : null) : null,
            name: array_key_exists('name', $validated) ? ($validated['name'] !== null ? (string) $validated['name'] : null) : null,
            timezone: array_key_exists('timezone', $validated) ? ($validated['timezone'] !== null ? (string) $validated['timezone'] : null) : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'first_name' => $this->firstName,
            'last_name' => $this->lastName,
            'name' => $this->name,
            'timezone' => $this->timezone,
        ], static fn (mixed $v): bool => $v !== null);
    }
}
