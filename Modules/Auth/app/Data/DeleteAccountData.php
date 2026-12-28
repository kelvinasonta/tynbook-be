<?php

namespace Modules\Auth\Data;

use Modules\Auth\Http\Requests\DeleteAccountRequest;

readonly class DeleteAccountData
{
    public function __construct(
        public ?string $currentPassword = null,
        public ?string $ipAddress = null,
    ) {}

    public static function fromRequest(DeleteAccountRequest $request): self
    {
        $validated = $request->validated();

        return new self(
            currentPassword: isset($validated['current_password']) ? (string) $validated['current_password'] : null,
            ipAddress: $request->ip(),
        );
    }
}
