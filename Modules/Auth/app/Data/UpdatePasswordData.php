<?php

namespace Modules\Auth\Data;

use Modules\Auth\Http\Requests\UpdatePasswordRequest;

readonly class UpdatePasswordData
{
    public function __construct(
        public ?string $currentPassword,
        public string $password,
        public bool $revokeOtherSessions,
        public ?int $currentTokenId,
        public ?string $ipAddress,
        public ?string $userAgent,
    ) {}

    public static function fromRequest(UpdatePasswordRequest $request): self
    {
        $validated = $request->validated();
        $user = $request->user();
        $currentToken = $user?->currentAccessToken();
        $currentTokenId = $currentToken instanceof \Laravel\Sanctum\PersonalAccessToken ? $currentToken->id : null;

        return new self(
            currentPassword: isset($validated['current_password']) ? (string) $validated['current_password'] : null,
            password: (string) $validated['password'],
            revokeOtherSessions: $request->boolean('revoke_other_sessions', true),
            currentTokenId: $currentTokenId,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );
    }
}
