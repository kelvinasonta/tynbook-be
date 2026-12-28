<?php

namespace Modules\Auth\Actions;

use Modules\Auth\Models\User;

class RevokeUserSessionsAction
{
    public function revokeOtherTokens(User $user, ?int $exceptTokenId = null): int
    {
        return $user->tokens()
            ->when($exceptTokenId !== null, fn ($q) => $q->where('id', '!=', $exceptTokenId))
            ->delete();
    }

    public function revokeTokenById(User $user, int $tokenId): int
    {
        return $user->tokens()->where('id', $tokenId)->delete();
    }

    public function revokeTokensByPrefix(User $user, string $prefix): int
    {
        return $user->tokens()->where('name', 'like', "{$prefix}%")->delete();
    }

    public function revokeAll(User $user): void
    {
        $user->tokens()->delete();
    }
}
