<?php

namespace Modules\Auth\Actions;

use Modules\Auth\Data\VerifyEmailData;
use Modules\Auth\Models\User;
use Modules\Shared\Services\CacheService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class VerifyEmailAction
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly SendEmailVerificationAction $sendAction,
        private readonly CacheService $cache,
    ) {}

    public function execute(VerifyEmailData $data): User
    {
        $user = User::whereRaw('LOWER(email) = ?', [$data->email])->first();

        if (! $user) {
            throw ValidationException::withMessages([
                'email' => ['We could not verify this email address.'],
            ]);
        }

        if ($user->hasVerifiedEmail()) {
            throw ValidationException::withMessages([
                'email' => ['This email address is already verified. Please sign in.'],
            ]);
        }

        $key = $this->sendAction->cacheKey($user->id);
        $payload = $this->cache->get($key);

        if (! is_array($payload) || ($payload['expires_at'] ?? 0) < now()->timestamp) {
            throw ValidationException::withMessages([
                'code' => ['Verification code has expired. Please request a new one.'],
            ]);
        }

        if (($payload['attempts'] ?? 0) >= self::MAX_ATTEMPTS) {
            $this->cache->forget($key);
            throw ValidationException::withMessages([
                'code' => ['Too many invalid attempts. Please request a new verification code.'],
            ]);
        }

        $tokenMatches = $data->token !== null
            && $data->token !== ''
            && hash_equals((string) ($payload['token_hash'] ?? ''), hash('sha256', $data->token));

        $codeMatches = $data->code !== null
            && $data->code !== ''
            && Hash::check($data->code, (string) ($payload['code_hash'] ?? ''));

        if (! $tokenMatches && ! $codeMatches) {
            $payload['attempts'] = (int) ($payload['attempts'] ?? 0) + 1;
            $ttlSeconds = max(1, (int) ($payload['expires_at'] - now()->timestamp));
            $this->cache->put($key, $payload, $ttlSeconds);

            throw ValidationException::withMessages([
                'code' => ['The verification code or link is invalid.'],
            ]);
        }

        $user->markEmailAsVerified();
        $this->cache->forget($key);

        return $user->fresh();
    }
}
