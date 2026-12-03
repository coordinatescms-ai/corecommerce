<?php

namespace App\Search;

use App\Services\CategoryCatalog;
use App\Services\StorefrontProductService;

/**
 * What the storefront needs from the search: the results page and the autocomplete.
 * The engine (ProductSearchInterface) only finds products; cards, category names and highlighting are prepared here.
 */
final class SearchService
{
    public const SUGGEST_PRODUCTS = 6;
    public const SUGGEST_CATEGORIES = 3;
    public const FACETS = 8;

    public function __construct(
        private ProductSearchInterface $engine,
        private StorefrontProductService $cards,
        private CategoryCatalog $catalog
    ) {
    }

    /**
     * @return array{cards: array<int,array<string,mixed>>, total: int, page: int, pages: int, categories: array<int,array<string,mixed>>}
     */
    public function results(SearchQuery $query, int $perPage): array
    {
        $ids = $query->categoryId > 0 && $this->catalog->find($query->categoryId) !== null ? $this->catalog->descendantIds($query->categoryId) : [];
        $found = $this->engine->search($query, $ids, $perPage);
        $categories = [];

        foreach ($this->engine->categoryCounts($query, self::FACETS) as $row) {
            $category = $this->catalog->find($row['id']);

            if ($category !== null) {
                $categories[] = ['id' => $row['id'], 'name' => (string) $category->name, 'count' => $row['count'], 'active' => $row['id'] === $query->categoryId];
            }
        }

        return [
            'cards' => $this->cards->cards($found['products']),
            'total' => $found['total'],
            'page' => $found['page'],
            'pages' => $found['pages'],
            'categories' => $categories,
        ];
    }

    /**
     * @return array{products: array<int,array<string,mixed>>, categories: array<int,array<string,mixed>>, total: int}
     */
    public function suggestions(SearchQuery $query): array
    {
        $products = $this->engine->suggest($query, self::SUGGEST_PRODUCTS);
        $cards = [];

        foreach ($this->cards->cards($products) as $card) {
            $card['name_parts'] = Highlighter::parts((string) $card['name'], $query->terms);
            unset($card['description']);
            $cards[] = $card;
        }

        $categories = [];

        foreach ($this->engine->matchingCategoryIds($query, self::SUGGEST_CATEGORIES) as $id) {
            $category = $this->catalog->find($id);

            if ($category !== null) {
                $categories[] = ['name_parts' => Highlighter::parts((string) $category->name, $query->terms), 'url' => $this->catalog->url($category)];
            }
        }

        $total = count($cards) < self::SUGGEST_PRODUCTS ? count($cards) : $this->engine->search($query, [], 1)['total'];

        return ['products' => $cards, 'categories' => $categories, 'total' => $total];
    }
}
