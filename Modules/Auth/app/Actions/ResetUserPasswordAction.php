<?php

namespace Modules\Auth\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\Auth\Models\User;

class ResetUserPasswordAction
{
    public function execute(User $user, string $newPassword, string $email): void
    {
        DB::transaction(function () use ($user, $newPassword, $email): void {
            $user->forceFill([
                'password' => Hash::make($newPassword),
                'remember_token' => Str::random(60),
            ])->save();

            // Revoke all active API tokens and sessions so compromised sessions are invalidated
            $user->tokens()->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            DB::table('password_reset_tokens')->where('email', $email)->delete();
        });
    }
}
