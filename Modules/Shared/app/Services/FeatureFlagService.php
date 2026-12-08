<?php

namespace Modules\Shared\Services;

class FeatureFlagService
{
    /**
     * @return array<string, bool>
     */
    public function all(): array
    {
        /** @var array<string, mixed> $raw */
        $raw = config('features', []);

        return collect($raw)
            ->map(fn (mixed $enabled): bool => (bool) $enabled)
            ->all();
    }

    public function isEnabled(string $flag): bool
    {
        return (bool) config("features.{$flag}", false);
    }
}
