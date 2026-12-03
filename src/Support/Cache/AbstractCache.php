<?php

namespace App\Support\Cache;

abstract class AbstractCache implements CacheInterface
{
    public function has(string $key): bool
    {
        return $this->get($key, $this) !== $this;
    }

    public function remember(string $key, int $ttlSeconds, callable $compute): mixed
    {
        $hit = $this->get($key, $this);

        if ($hit !== $this) {
            return $hit;
        }

        $value = $compute();

        if ($value !== null) {
            $this->set($key, $value, $ttlSeconds);
        }

        return $value;
    }

    /** Keys are hashed: any characters are allowed, the storage never sees them. */
    protected function storageKey(string $prefix, string $key): string
    {
        return $prefix . hash('sha256', $key);
    }
}
