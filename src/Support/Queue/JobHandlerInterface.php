<?php

namespace App\Support\Queue;

interface JobHandlerInterface
{
    /**
     * Does the work. Any exception means "try again later" (with backoff) unless it implements
     * UnrecoverableJobInterface, which fails the job at once. Handlers must be idempotent:
     * a job can be delivered more than once.
     */
    public function handle(array $payload): void;
}
