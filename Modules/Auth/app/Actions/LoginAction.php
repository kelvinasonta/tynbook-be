<?php

namespace Modules\Auth\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Modules\Auth\Data\LoginData;
use Modules\Auth\Exceptions\AccountSuspended;
use Modules\Auth\Exceptions\InvalidCredentials;
use Modules\Auth\Exceptions\TooManyLoginAttempts;
use Modules\Auth\Models\User;
use Modules\Shared\Data\RequestContextData;

class LoginAction
{
    public function __construct(
        private readonly LoginAttemptAction $loginAttemptAction,
    ) {}

    public function execute(
        LoginData $data,
        RequestContextData $context = new RequestContextData(),
    ): User {
        $throttleKey = Str::transliterate(Str::lower($data->email) . '|' . ($context->ipAddress ?? 'unknown'));

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $this->loginAttemptAction->execute($data->email, false, $context, 'rate_limited');
            throw new TooManyLoginAttempts(RateLimiter::availableIn($throttleKey));
        }

        $user = User::where('email', $data->email)->first();

        if (! $user || ! Hash::check($data->password, (string) $user->password)) {
            RateLimiter::hit($throttleKey, 60);
            $this->loginAttemptAction->execute($data->email, false, $context, 'invalid_credentials', $user?->id);
            throw new InvalidCredentials();
        }

        if ($user->is_suspended) {
            RateLimiter::hit($throttleKey, 60);
            $this->loginAttemptAction->execute($data->email, false, $context, 'account_suspended', $user->id);
            throw new AccountSuspended();
        }

        RateLimiter::clear($throttleKey);

        DB::transaction(function () use ($user, $data, $context) {
            $this->loginAttemptAction->execute($data->email, true, $context, null, $user->id);

            $user->forceFill([
                'last_login_at' => now(),
                'last_login_ip' => $context->ipAddress,
            ])->save();
        });

        return $user;
    }
}
