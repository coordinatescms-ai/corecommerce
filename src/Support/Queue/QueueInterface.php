<?php

namespace App\Support\Queue;

interface QueueInterface
{
    /** Adds a job; returns its id (0 when it was run at once and finished). */
    public function push(string $type, array $payload, int $delaySeconds = 0, int $maxAttempts = JobBackoff::DEFAULT_ATTEMPTS): int;
}
