<?php

namespace App\Support\Cache;

/** Redis cache (ext-redis). Values are JSON; every key expires. */
class RedisCache extends AbstractCache
{
    public function __construct(private \Redis $redis, private string $prefix = '')
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $raw = $this->redis->get($this->storageKey($this->prefix, $key));

        if (!is_string($raw)) {
            return $default;
        }

        $entry = json_decode($raw, true);

        return is_array($entry) && array_key_exists('v', $entry) ? $entry['v'] : $default;
    }

    public function set(string $key, mixed $value, int $ttlSeconds): void
    {
        $this->redis->setex($this->storageKey($this->prefix, $key), max(1, $ttlSeconds), json_encode(['v' => $value], JSON_THROW_ON_ERROR));
    }

    public function delete(string $key): void
    {
        $this->redis->del($this->storageKey($this->prefix, $key));
    }

    /** Deletes the keys of this cache only (its prefix). Without a prefix nothing is deleted: the database may hold other data. */
    public function clear(): void
    {
        if ($this->prefix === '') {
            return;
        }

        $cursor = null;

        do {
            $keys = $this->redis->scan($cursor, $this->prefix . '*', 200);

            if (is_array($keys) && $keys !== []) {
                $this->redis->del($keys);
            }
        } while ($cursor !== 0 && $cursor !== null);
    }
}
