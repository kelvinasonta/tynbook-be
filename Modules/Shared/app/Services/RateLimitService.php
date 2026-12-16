<?php

namespace Modules\Shared\Services;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class RateLimitService
{
    /**
     * Build a deterministic, PII-safe rate limiter key from a namespace and identifier parts.
     */
    public function key(string $namespace, string ...$parts): string
    {
        $normalized = array_map(
            static fn (string $part): string => strtolower(trim($part)),
            $parts,
        );

        return $namespace . ':' . sha1(implode('|', $normalized));
    }

    public function tooManyAttempts(string $key, int $maxAttempts): bool
    {
        return RateLimiter::tooManyAttempts($key, $maxAttempts);
    }

    public function hit(string $key, int $decaySeconds = 60): int
    {
        return RateLimiter::hit($key, $decaySeconds);
    }

    public function clear(string $key): void
    {
        RateLimiter::clear($key);
    }

    public function availableIn(string $key): int
    {
        return RateLimiter::availableIn($key);
    }

    /**
     * Check a single rate-limit bucket and record a hit if allowed.
     */
    public function attempt(string $key, int $maxAttempts, int $decaySeconds): bool
    {
        if ($this->tooManyAttempts($key, $maxAttempts)) {
            return false;
        }

        $this->hit($key, $decaySeconds);

        return true;
    }

    /**
     * Check multiple rate-limit buckets together and record hits only if all pass.
     *
     * @param  list<array{key: string, max: int, decay: int}>  $rules
     */
    public function attemptAll(array $rules): bool
    {
        foreach ($rules as $rule) {
            if ($this->tooManyAttempts($rule['key'], $rule['max'])) {
                return false;
            }
        }

        foreach ($rules as $rule) {
            $this->hit($rule['key'], $rule['decay']);
        }

        return true;
    }

    /**
     * Build standard per-IP + per-email Laravel route rate limits.
     *
     * @return list<Limit>
     */
    public function forIpAndEmail(
        Request $request,
        int $ipMax = 10,
        int $emailMax = 3,
        int $decayMinutes = 15,
        string $prefix = 'route',
        string $emailField = 'email',
    ): array {
        $email = strtolower(trim((string) $request->input($emailField, '')));
        $limits = [
            Limit::perMinutes($decayMinutes, $ipMax)->by($prefix . ':ip:' . $request->ip()),
        ];

        if ($email !== '') {
            $limits[] = Limit::perMinutes($decayMinutes, $emailMax)->by($prefix . ':email:' . sha1($email));
        }

        return $limits;
    }
}
