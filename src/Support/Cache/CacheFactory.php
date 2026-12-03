<?php

namespace App\Support\Cache;

class CacheFactory
{
    /**
     * @param array $cache  config['cache']  (driver, path, prefix)
     * @param array $redis  config['redis']  (host, port, password)
     * A Redis that is not reachable must not take the shop down: the file cache is used instead.
     */
    public static function make(array $cache, array $redis = []): CacheInterface
    {
        $prefix = (string) ($cache['prefix'] ?? '');
        $driver = (string) ($cache['driver'] ?? 'file');

        if ($driver === 'redis' && class_exists(\Redis::class)) {
            try {
                $client = new \Redis();
                $client->connect((string) ($redis['host'] ?? '127.0.0.1'), (int) ($redis['port'] ?? 6379), 1.5);
                $password = $redis['password'] ?? null;

                if (is_string($password) && $password !== '' && $password !== 'null') {
                    $client->auth($password);
                }

                return new RedisCache($client, $prefix);
            } catch (\Throwable $e) {
                error_log('Redis cache unavailable, using files: ' . $e->getMessage());
            }
        }

        if ($driver === 'array') {
            return new ArrayCache();
        }

        return new FileCache((string) ($cache['path'] ?? sys_get_temp_dir()), $prefix);
    }
}
