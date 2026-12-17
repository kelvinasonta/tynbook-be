<?php

namespace Modules\Auth\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\Auth\Models\User;

class CreatePasswordResetTokenAction
{
    /**
     * Generate and store a hashed password reset token and return the display code and reset URL.
     *
     * @return array{display_code: string, reset_url: string}
     */
    public function execute(User $user): array
    {
        $plainToken = Str::random(64);
        $displayCode = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => strtolower($user->email)],
            [
                'token' => Hash::make($plainToken),
                'created_at' => now(),
            ]
        );

        $frontendBase = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');
        $resetUrl = $frontendBase . '/reset-password?token=' . urlencode($plainToken) . '&email=' . urlencode($user->email);

        return [
            'display_code' => $displayCode,
            'reset_url' => $resetUrl,
        ];
    }
}
