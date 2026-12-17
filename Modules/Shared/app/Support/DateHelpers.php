<?php

namespace Modules\Shared\Support;

use Carbon\CarbonInterface;

class DateHelpers
{
    /**
     * Format a timestamp in UTC for user-facing security and activity notifications.
     */
    public static function formatUtcTimestamp(?CarbonInterface $timestamp = null): string
    {
        return ($timestamp ?? now())
            ->copy()
            ->utc()
            ->format('M j, Y \a\t H:i \U\T\C');
    }
}
