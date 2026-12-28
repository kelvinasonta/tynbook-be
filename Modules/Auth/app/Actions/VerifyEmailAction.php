<?php

namespace Modules\Auth\Actions;

use Illuminate\Support\Facades\Hash;
use Modules\Auth\Data\VerifyEmailData;
use Modules\Auth\Events\EmailVerifiedEvent;
use Modules\Auth\Exceptions\ExpiredVerificationCodeException;
use Modules\Auth\Exceptions\InvalidEmailVerificationRequestException;
use Modules\Auth\Exceptions\InvalidVerificationCodeException;
use Modules\Auth\Exceptions\TooManyVerificationAttemptsException;
use Modules\Auth\Models\User;
use Modules\Shared\Services\CacheService;

class VerifyEmailAction
{
    private const MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly SendEmailVerificationAction $sendAction,
        private readonly CacheService $cache,
    ) {}

    public function execute(VerifyEmailData $data): User
    {
        $user = User::where('email', $data->email)->first();

        if (! $user || $user->hasVerifiedEmail()) {
            throw new InvalidEmailVerificationRequestException();
        }

        $key = $this->sendAction->cacheKey($user->id);
        $payload = $this->cache->get($key);

        if (! is_array($payload) || ($payload['expires_at'] ?? 0) < now()->timestamp) {
            throw new ExpiredVerificationCodeException();
        }

        if (($payload['attempts'] ?? 0) >= self::MAX_ATTEMPTS) {
            $this->cache->forget($key);
            throw new TooManyVerificationAttemptsException();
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

            throw new InvalidVerificationCodeException();
        }

        $user->markEmailAsVerified();
        $this->cache->forget($key);

        $freshUser = $user->fresh();
        EmailVerifiedEvent::dispatch($freshUser);

        return $freshUser;
    }
}
