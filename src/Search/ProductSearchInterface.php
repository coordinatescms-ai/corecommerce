<?php

namespace App\Search;

use App\Models\Product;

/**
 * The search engine of the storefront. The default implementation reads the shop tables; a plugin can bind another one
 * (OpenSearch, Meilisearch, ...) to this interface and nothing else in the shop changes.
 */
interface ProductSearchInterface
{
    /**
     * @param int[] $categoryIds limit to these categories (empty = the whole catalog)
     * @return array{products: Product[], total: int, page: int, pages: int}
     */
    public function search(SearchQuery $query, array $categoryIds, int $perPage): array;

    /**
     * How many matches each category has (the query without the category limit), biggest first.
     *
     * @return array<int,array{id: int, count: int}>
     */
    public function categoryCounts(SearchQuery $query, int $limit): array;

    /**
     * The best matches for the autocomplete.
     *
     * @return Product[]
     */
    public function suggest(SearchQuery $query, int $limit): array;

    /** Names of categories matching the words (for the autocomplete). @return int[] category ids */
    public function matchingCategoryIds(SearchQuery $query, int $limit): array;
}
