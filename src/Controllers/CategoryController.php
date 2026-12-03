<?php

namespace App\Controllers;

use App\Catalog\CatalogLayout;
use App\Catalog\FilterQuery;
use App\Services\CatalogFilterService;
use App\Services\CategoryCatalog;
use App\Services\StorefrontProductService;
use App\Services\SeoService;
use CoreCommerce\Controllers\BaseController;

class CategoryController extends BaseController
{
    public function index()
    {
        $catalog = $this->make(CategoryCatalog::class);

        // "Catalog of products": the products of all categories, "show more" loads the next portion
        $ids = [];

        foreach ($catalog->roots() as $root) {
            $ids = array_merge($ids, $catalog->descendantIds((int) $root->id));
        }

        $query = FilterQuery::fromArray($this->request()->query->all());
        $perPage = CatalogLayout::perPage();
        $result = $this->make(CatalogFilterService::class)->search(array_values(array_unique($ids)), $query, $perPage);
        $cards = $this->make(StorefrontProductService::class)->cards($result['products']);
        $pagination = $this->pagination('/categories', $result['page'], $result['pages']);
        $shown = min($result['total'], $result['page'] * $perPage);

        if ($this->request()->header('X-Requested-With') === 'XMLHttpRequest') {
            $exists = $query->page <= $result['pages'];
            $html = $exists ? $this->make('view')->render('_product_grid_items.twig', ['product_cards' => $cards]) : '';

            $this->json([
                'ok' => true,
                'html' => $html,
                'next' => $exists ? $pagination['next'] : null,
                'shown' => $exists ? $shown : $result['total'],
                'total' => $result['total'],
            ]);
            return;
        }

        $this->view('categories', [
            'seo' => $this->make(SeoService::class)->forCategories(),
            'canonical' => '/categories',
            'product_cards' => $cards,
            'catalog_columns' => CatalogLayout::columns(),
            'shown' => $shown,
            'total' => $result['total'],
            'pagination' => $pagination,
            'cards' => $this->cards($catalog, $catalog->roots()),
            'sidebar' => $catalog->sidebar(null),
        ]);
    }

    /**
     * /categories/{root}/{child}/... - the URL must be the full chain of slugs.
     * Any other URL of an existing category (only the last slug, a trailing slash, other letter case)
     * is redirected to the canonical one.
     */
    public function show($path)
    {
        $catalog = $this->make(CategoryCatalog::class);
        $path = (string) $path;
        $slugs = explode('/', trim($path, '/'));
        $category = $catalog->resolve($slugs);

        if ($category === null) {
            $this->notFound();
        }

        $canonical = $catalog->url($category);

        // $path is already URL-decoded by the router, so compare with the decoded canonical URL.
        $rawPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);

        // An encoded slash (%2F) must not pose as a path separator.
        if ('/categories/' . $path !== rawurldecode($canonical) || stripos($rawPath, '%2f') !== false) {
            $this->redirect($canonical, 301);
        }

        $subcategories = $catalog->children((int) $category->id);

        // Products of the category itself and of all its descendants, narrowed by the filters of the query string.
        $query = FilterQuery::fromArray($this->request()->query->all());
        $filterService = $this->make(CatalogFilterService::class);
        $categoryIds = $catalog->descendantIds((int) $category->id);
        $result = $filterService->search($categoryIds, $query);

        $this->view('category', [
            'category' => $category,
            'breadcrumbs' => $catalog->ancestors($category),
            'cards' => $this->cards($catalog, $subcategories),
            'products' => $result['products'],
            'product_cards' => $this->make(StorefrontProductService::class)->cards($result['products']),
            'filters' => $filterService->filters($categoryIds, $query),
            'filtered' => $query->isFiltered(),
            'total' => $result['total'],
            'sort' => $query->sort,
            'sorts' => $this->sortLinks($canonical, $query),
            'pagination' => $this->pagination($canonical, $result['page'], $result['pages']),
            'filter_action' => $canonical,
            // pagination, sorting and filters all point to the first, clean page of the category
            'canonical' => $canonical,
            'sidebar' => $catalog->sidebar($category),
            'seo' => $this->make(SeoService::class)->forCategory($category, (int) $result['page']),
        ]);
    }

    /**
     * @param \App\Models\Category[] $categories
     * @return array<int,array{name: string, url: string, image: ?string}>
     */
    private function cards(CategoryCatalog $catalog, array $categories): array
    {
        return array_map(fn ($category) => [
            'name' => (string) $category->name,
            'url' => $catalog->url($category),
            'image' => $category->image ?: null,
        ], $categories);
    }

    /** @return array<int,array{key: string, url: string, active: bool}> sort links that keep the chosen filters */
    private function sortLinks(string $base, FilterQuery $query): array
    {
        $links = [];

        foreach (FilterQuery::SORTS as $sort) {
            $links[] = [
                'key' => $sort,
                'url' => $this->url($base, ['sort' => $sort === 'new' ? null : $sort, 'page' => null]),
                'active' => $query->sort === $sort,
            ];
        }

        return $links;
    }

    /** @return array{page: int, pages: int, prev: ?string, next: ?string, links: array<int,array{page: int, url: string, current: bool}>} */
    private function pagination(string $base, int $page, int $pages): array
    {
        $numbers = array_unique(array_filter(array_merge([1, $pages], range(max(1, $page - 2), min($pages, $page + 2))), fn (int $n) => $n >= 1 && $n <= $pages));
        sort($numbers);

        return [
            'page' => $page,
            'pages' => $pages,
            'prev' => $page > 1 ? $this->url($base, ['page' => $page - 1 > 1 ? $page - 1 : null]) : null,
            'next' => $page < $pages ? $this->url($base, ['page' => $page + 1]) : null,
            'links' => array_map(fn (int $n) => ['page' => $n, 'url' => $this->url($base, ['page' => $n > 1 ? $n : null]), 'current' => $n === $page], $numbers),
        ];
    }

    /** The current query string with some keys replaced (null removes the key). */
    private function url(string $base, array $change): string
    {
        $params = array_filter($this->request()->query->all(), fn ($key) => is_string($key) || is_int($key), ARRAY_FILTER_USE_KEY);

        foreach ($change as $key => $value) {
            if ($value === null) {
                unset($params[$key]);
            } else {
                $params[$key] = (string) $value;
            }
        }

        $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        return $query === '' ? $base : $base . '?' . $query;
    }
}
