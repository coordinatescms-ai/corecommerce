<?php

namespace App\Search;

use App\Services\CategoryCatalog;
use App\Services\StorefrontProductService;
use CoreCommerce\Core\Application;

/** Wires the storefront search into the container. A plugin replaces the engine by binding its own ProductSearchInterface. */
final class SearchServiceProvider
{
    public static function register(Application $app): void
    {
        $c = $app->getContainer();

        $c->singleton(ProductSearchInterface::class, fn () => new DatabaseProductSearch());
        $c->singleton(SearchService::class, fn ($c) => new SearchService($c->make(ProductSearchInterface::class), $c->make(StorefrontProductService::class), $c->make(CategoryCatalog::class)));
    }
}
