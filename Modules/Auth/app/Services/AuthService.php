<?php

namespace Modules\Auth\Services;

use Modules\Auth\Models\User;
use Modules\Shared\Data\RequestContextData;

class AuthService
{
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
}
