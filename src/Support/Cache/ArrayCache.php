<?php

namespace App\Support\Cache;

/** Per-request cache (tests, CLI). */
class ArrayCache extends AbstractCache
{
    /** @var array<string,array{0:int,1:string}> */
    private array $items = [];

    public function get(string $key, mixed $default = null): mixed
    {
        if (!isset($this->items[$key]) || $this->items[$key][0] < time()) {
            unset($this->items[$key]);

            return $default;
        }

        return json_decode($this->items[$key][1], true);
    }

    public function set(string $key, mixed $value, int $ttlSeconds): void
    {
        $this->items[$key] = [time() + $ttlSeconds, json_encode($value, JSON_THROW_ON_ERROR)];
    }

    public function clear(): void
    {
        $this->items = [];
    }

    public function delete(string $key): void
    {
        unset($this->items[$key]);
    }
}
