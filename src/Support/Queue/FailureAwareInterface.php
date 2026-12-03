<?php

namespace App\Support\Queue;

/** Optional: the handler is told when its job has failed for good (attempts used up or unrecoverable error). */
interface FailureAwareInterface
{
    public function failed(array $payload, \Throwable $error): void;
}
