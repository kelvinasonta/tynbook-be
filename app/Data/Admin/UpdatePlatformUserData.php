<?php

namespace App\Data\Admin;

use App\Http\Requests\Admin\UpdatePlatformUserRequest;

readonly class UpdatePlatformUserData
{
    public function __construct(
        public bool $hasName,
        public ?string $name,
        public bool $hasIsSuspended,
        public ?bool $isSuspended,
        public bool $hasIsSuperAdmin,
        public ?bool $isSuperAdmin,
    ) {}

    public static function fromRequest(UpdatePlatformUserRequest $request): self
    {
        $validated = $request->validated();

        return new self(
            hasName: array_key_exists('name', $validated),
            name: isset($validated['name']) ? (string) $validated['name'] : null,
            hasIsSuspended: array_key_exists('is_suspended', $validated),
            isSuspended: array_key_exists('is_suspended', $validated) ? (bool) $validated['is_suspended'] : null,
            hasIsSuperAdmin: array_key_exists('is_super_admin', $validated),
            isSuperAdmin: array_key_exists('is_super_admin', $validated) ? (bool) $validated['is_super_admin'] : null,
        );
    }
}
