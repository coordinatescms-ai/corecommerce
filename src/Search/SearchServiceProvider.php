<?php

declare(strict_types=1);

namespace App\Search;

use App\Services\CategoryCatalog;
use App\Services\StorefrontProductService;
use App\Translation\TranslationSql;
use CoreCommerce\Core\Application;

/** Wires the storefront search into the container. A plugin replaces the engine by binding its own ProductSearchInterface. */
final class SearchServiceProvider
{
    public static function register(Application $app): void
    {
        $c = $app->getContainer();

        $c->singleton(ProductSearchInterface::class, fn ($c) => new DatabaseProductSearch($c->make(TranslationSql::class)));
        $c->singleton(SearchService::class, fn ($c) => new SearchService($c->make(ProductSearchInterface::class), $c->make(StorefrontProductService::class), $c->make(CategoryCatalog::class)));
    }
}
