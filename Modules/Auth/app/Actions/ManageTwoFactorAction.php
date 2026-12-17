<?php

namespace Modules\Auth\Actions;

use Modules\Auth\Models\User;

class ManageTwoFactorAction
{
    /**
     * @param  list<string>  $hashedCodes
     */
    public function storeProvision(User $user, string $secret, array $hashedCodes): void
    {
        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => $hashedCodes,
            'two_factor_confirmed_at' => null,
        ])->save();
    }

    public function markConfirmed(User $user): void
    {
        $user->forceFill(['two_factor_confirmed_at' => now()])->save();
    }

    /**
     * @param  list<string>  $hashedCodes
     */
    public function updateRecoveryCodes(User $user, array $hashedCodes): void
    {
        $user->forceFill(['two_factor_recovery_codes' => $hashedCodes])->save();
    }

    public function clear(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();
    }
}
