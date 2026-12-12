<?php

namespace Modules\Shared\Services;

use Closure;
use DateInterval;
use DateTimeInterface;
use Illuminate\Support\Facades\Cache;

class CacheService
{
    public function get(string $key, mixed $default = null): mixed
    {
        return Cache::get($key, $default);
    }

    public function put(
        string $key,
        mixed $value,
        DateTimeInterface|DateInterval|int|null $ttl = null,
    ): bool {
        return Cache::put($key, $value, $ttl);
    }

    public function has(string $key): bool
    {
        return Cache::has($key);
    }

    public function forget(string $key): bool
    {
        return Cache::forget($key);
    }

    public function pull(string $key, mixed $default = null): mixed
    {
        return Cache::pull($key, $default);
    }

    public function remember(
        string $key,
        DateTimeInterface|DateInterval|int|null $ttl,
        Closure $callback,
    ): mixed {
        return Cache::remember($key, $ttl, $callback);
    }
}
