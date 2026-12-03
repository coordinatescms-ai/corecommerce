<?php

namespace App\Delivery;

use App\Delivery\Contracts\DirectoryProviderInterface;
use App\Delivery\Exceptions\TemporaryCarrierException;
use App\Support\Cache\CacheInterface;

/**
 * Cached lists of cities / warehouses of the carriers. Checkout never waits for a carrier API:
 *  - a fresh copy (24 h) is served from the cache;
 *  - a stale copy (7 days) is served when the carrier is down;
 *  - cron (`php bin/console delivery:sync`) refreshes the lists once a day.
 */
class DirectoryService
{
    public const FRESH_TTL = 86400;
    public const STALE_TTL = 604800;
    public const LIMIT = 20;

    public function __construct(private CarrierRegistry $carriers, private CacheInterface $cache)
    {
    }

    /**
     * Search in a list; for the buyer's autocomplete.
     *
     * @return array<int,array{id:string,name:string}>
     * @throws TemporaryCarrierException when there is neither a fresh nor a stale copy and the carrier is down
     */
    public function search(string $carrierCode, string $kind, string $query, array $context = [], int $limit = self::LIMIT): array
    {
        $list = $this->list($carrierCode, $kind, $context);
        $query = trim($query);
        $limit = max(1, min($limit, 50));
        $starts = $inside = [];

        foreach ($list as $item) {
            if ($query === '') {
                $starts[] = $item;
            } else {
                $at = mb_stripos($item['name'], $query);

                if ($at === 0) {
                    $starts[] = $item;
                } elseif ($at !== false) {
                    $inside[] = $item;
                }
            }

            // names that start with the query come first: stop early only when they alone fill the answer
            if (count($starts) >= $limit) {
                break;
            }
        }

        return array_slice(array_merge($starts, $inside), 0, $limit);
    }

    /** @return array<int,array{id:string,name:string}> */
    public function list(string $carrierCode, string $kind, array $context = []): array
    {
        $provider = $this->provider($carrierCode);
        $key = $this->key($carrierCode, $kind, $context);
        $fresh = $this->cache->get($key);

        if (is_array($fresh)) {
            return $fresh;
        }

        try {
            return $this->refresh($provider, $carrierCode, $kind, $context);
        } catch (TemporaryCarrierException $e) {
            $stale = $this->cache->get($key . ':stale');

            if (is_array($stale)) {
                return $stale;
            }

            throw $e;
        }
    }

    /**
     * Cron entry: reloads the lists that need no context from every carrier.
     *
     * @return array<string,array<string,int|string>> carrier => kind => number of items, or "error"
     */
    public function warm(): array
    {
        $report = [];

        foreach ($this->carriers->all() as $code => $carrier) {
            if (!$carrier instanceof DirectoryProviderInterface) {
                continue;
            }

            foreach ($carrier->warmableKinds() as $kind) {
                try {
                    $report[$code][$kind] = count($this->refresh($carrier, $code, $kind, []));
                } catch (\Throwable $e) {
                    error_log("Directory {$code}/{$kind} was not refreshed: " . $e->getMessage());
                    $report[$code][$kind] = 'error';
                }
            }
        }

        return $report;
    }

    private function refresh(DirectoryProviderInterface $provider, string $code, string $kind, array $context): array
    {
        $items = [];

        foreach ($provider->fetchDirectory($kind, $context) as $item) {
            if (isset($item['id'], $item['name']) && is_string($item['id']) && is_string($item['name'])) {
                $items[] = ['id' => $item['id'], 'name' => $item['name']];
            }
        }

        $key = $this->key($code, $kind, $context);
        $this->cache->set($key, $items, self::FRESH_TTL);
        $this->cache->set($key . ':stale', $items, self::STALE_TTL);

        return $items;
    }

    private function provider(string $code): DirectoryProviderInterface
    {
        $carrier = $this->carriers->get($code);

        if (!$carrier instanceof DirectoryProviderInterface) {
            throw new \InvalidArgumentException("Carrier \"{$code}\" has no directories.");
        }

        return $carrier;
    }

    private function key(string $code, string $kind, array $context): string
    {
        ksort($context);

        return 'delivery.dir.' . $code . '.' . $kind . '.' . sha1(json_encode($context));
    }
}
