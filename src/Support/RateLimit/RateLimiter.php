<?php

declare(strict_types=1);

namespace App\Support\RateLimit;

use App\Support\Cache\CacheInterface;
use Closure;

/**
 * Fixed-window counters in the shop cache: the one limiter for the whole project (core, modules, plugins).
 *
 * $scope names what is limited ("lc:poll", "auth:register"); the cache key is the scope, a hash of the visitor and the window number,
 * so an address is never stored. Two ways to count:
 *  - hit(): every try counts (floods of requests);
 *  - blocked() + fail(): only failures count (guessing of codes): a right try never slows a person down.
 */
final class RateLimiter
{
    /** @var Closure():int */
    private Closure $clock;

    /** @param (callable():int)|null $clock current time in seconds (a test can replace it) */
    public function __construct(private CacheInterface $cache, ?callable $clock = null)
    {
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn (): int => time();
    }

    /** Counts one try; false when the visitor has already used up $limit tries in the window of $seconds. */
    public function hit(string $scope, string $visitor, int $limit, int $seconds): bool
    {
        $key = $this->key($scope, $visitor, $seconds);
        $count = (int) $this->cache->get($key, 0) + 1;
        $this->cache->set($key, $count, $seconds + 30);

        return $count <= $limit;
    }

    /** True when $limit failures are already counted in the window (does not count anything). */
    public function blocked(string $scope, string $visitor, int $limit, int $seconds): bool
    {
        return (int) $this->cache->get($this->key($scope, $visitor, $seconds), 0) >= $limit;
    }

    /** Counts one failure. */
    public function fail(string $scope, string $visitor, int $seconds): void
    {
        $key = $this->key($scope, $visitor, $seconds);
        $this->cache->set($key, (int) $this->cache->get($key, 0) + 1, $seconds + 30);
    }

    private function key(string $scope, string $visitor, int $seconds): string
    {
        $seconds = max(1, $seconds);

        return $scope . ':' . hash('sha256', $visitor) . ':' . intdiv(($this->clock)(), $seconds);
    }
}
