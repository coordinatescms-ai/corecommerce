<?php

namespace App\Support\Queue;

final class JobBackoff
{
    public const DEFAULT_ATTEMPTS = 8;

    /** Seconds to wait after the Nth failed attempt: 30 s, 2 min, 10 min, 30 min, 1 h, 3 h, 6 h, 12 h. */
    private const STEPS = [30, 120, 600, 1800, 3600, 10800, 21600, 43200];

    public static function delay(int $attempt): int
    {
        return self::STEPS[max(0, min($attempt, count(self::STEPS)) - 1)];
    }
}
