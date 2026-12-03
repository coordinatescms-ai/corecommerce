<?php

namespace App\Delivery\Contracts;

use App\Delivery\Exceptions\TemporaryCarrierException;

/**
 * Optional (Interface Segregation): carriers with lists of cities / warehouses / postomats.
 * The core caches the lists (a day) and refreshes them from cron; the carrier only fetches them.
 */
interface DirectoryProviderInterface
{
    /** @return string[] kinds that need no context and can be warmed by cron (for example ["cities"]) */
    public function warmableKinds(): array;

    /**
     * @param string $kind    "cities", "warehouses", ...
     * @param array  $context for example ['city' => '<city id>'] for warehouses
     * @return array<int,array{id:string,name:string}>
     *
     * @throws TemporaryCarrierException
     */
    public function fetchDirectory(string $kind, array $context = []): array;
}
