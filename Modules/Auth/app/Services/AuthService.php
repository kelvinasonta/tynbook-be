<?php

namespace Modules\Auth\Services;

use Modules\Auth\Actions\RevokeUserSessionsAction;
use Modules\Auth\Models\User;
use Modules\Shared\Data\RequestContextData;

class AuthService
{
    public function __construct(
        private readonly RevokeUserSessionsAction $revokeSessions,
    ) {}

    /**
     * @param  list<string>  $abilities
     */
    public function issueToken(
        User $user,
        RequestContextData $context = new RequestContextData(),
        string $name = 'spa-token',
        array $abilities = ['*'],
    ): string {
        $parts = array_filter([
            $name,
            $context->ipAddress,
            $context->userAgent,
        ]);

        $tokenName = mb_substr(implode(' | ', $parts), 0, 255);

        return $user->createToken($tokenName, $abilities)->plainTextToken;
    }

    /**
     * @param  list<string>  $abilities
     */
    public function issueTempToken(
        User $user,
        RequestContextData $context = new RequestContextData(),
        string $name = 'verify-email-token',
        array $abilities = ['verify-email'],
    ): string {
        // Prune any previous unconsumed verification tokens so they don't accumulate
        $this->revokeSessions->revokeTokensByPrefix($user, $name);

        $parts = array_filter([
            $name,
            $context->ipAddress,
            $context->userAgent,
        ]);

        $tokenName = mb_substr(implode(' | ', $parts), 0, 255);

        return $user->createToken($tokenName, $abilities, now()->addMinutes(30))->plainTextToken;
    }
}
