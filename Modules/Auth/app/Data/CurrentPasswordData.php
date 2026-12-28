<?php

namespace Modules\Auth\Data;

use Modules\Auth\Http\Requests\CurrentPasswordRequest;

readonly class CurrentPasswordData
{
    public function __construct(
        public ?string $currentPassword = null,
        public ?string $ipAddress = null,
    ) {}

    public static function fromRequest(CurrentPasswordRequest $request): self
    {
        $validated = $request->validated();

        return new self(
            currentPassword: isset($validated['current_password']) ? (string) $validated['current_password'] : null,
            ipAddress: $request->ip(),
        );
    }
}
