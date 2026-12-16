<?php

namespace Modules\Auth\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Auth\Models\User;

class RevokeUserSessionsAction
{
    public function revokeOtherTokens(User $user, ?int $exceptTokenId = null, ?string $exceptSessionId = null): int
    {
        $revoked = $user->tokens()
            ->when($exceptTokenId !== null, fn ($q) => $q->where('id', '!=', $exceptTokenId))
            ->delete();

        if ($exceptSessionId !== null) {
            DB::table('sessions')
                ->where('user_id', $user->id)
                ->where('id', '!=', $exceptSessionId)
                ->delete();
        } else {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }

        return $revoked;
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
        DB::table('sessions')->where('user_id', $user->id)->delete();
    }
}
