<?php

namespace App\Support\Cache;

/**
 * Minimal cache contract. Values must be JSON-serialisable (arrays, scalars, null):
 * no PHP serialisation, so a poisoned cache entry can never instantiate objects.
 */
interface CacheInterface
{
    public function get(string $key, mixed $default = null): mixed;

    public function has(string $key): bool;

    public function set(string $key, mixed $value, int $ttlSeconds): void;

    public function delete(string $key): void;

    /** Removes everything this cache holds (only what belongs to it: its own directory files / its own key prefix). */
    public function clear(): void;

    /** Returns the cached value or computes, stores and returns it. A null result is not cached. */
    public function remember(string $key, int $ttlSeconds, callable $compute): mixed;
}
