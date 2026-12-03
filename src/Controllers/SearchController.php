<?php

namespace App\Controllers;

use App\Catalog\CatalogLayout;
use App\Support\RateLimit\RateLimiter;
use App\Search\SearchQuery;
use App\Search\SearchService;
use App\Support\StoreInfo;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\I18n\Translator;

/** Site search: the results page, the autocomplete and the browser's search descriptor. No SQL here: SearchService does the work. */
class SearchController extends BaseController
{
    /** GET /search?q=&sort=&category=&page= */
    public function index()
    {
        $query = SearchQuery::fromArray($this->request()->query->all());
        $translator = $this->make(Translator::class);
        $store = $this->make(StoreInfo::class);
        $perPage = CatalogLayout::perPage();
        $searchable = $query->isSearchable();
        $result = $searchable
            ? $this->make(SearchService::class)->results($query, $perPage)
            : ['cards' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'categories' => []];

        $title = $query->text === '' ? $translator->trans('search_title_empty') : $translator->trans('search_title', ['q' => $query->text]);

        // Search result pages are not for search engines: endless combinations of words, duplicates of the catalog.
        header('X-Robots-Tag: noindex, follow');

        $this->view('search', [
            'seo' => ['title' => $title . ' — ' . $store->getName(), 'description' => ''],
            'robots' => 'noindex,follow',
            'q' => $query->text,
            'search_q' => $query->text,
            'searchable' => $searchable,
            'too_short' => $query->text !== '' && !$searchable,
            'sort' => $query->sort,
            'sorts' => $this->sorts($query),
            'category_id' => $query->categoryId,
            'product_cards' => $result['cards'],
            'total' => $result['total'],
            'shown' => min($result['total'], $result['page'] * $perPage),
            'category_facets' => array_map(fn (array $c) => $c + ['url' => $this->url(['category' => $c['active'] ? null : $c['id'], 'page' => null])], $result['categories']),
            'all_categories_url' => $this->url(['category' => null, 'page' => null]),
            'catalog_columns' => CatalogLayout::columns(),
            'pagination' => $this->pagination($result['page'], $result['pages']),
        ]);
    }

    /** GET /search/suggest?q= : JSON for the autocomplete (the list itself is rendered by Twig, so it is escaped like any page). */
    public function suggest()
    {
        header('Cache-Control: private, max-age=30');
        header('X-Robots-Tag: noindex');

        $ip = \App\Security\ClientIp::current();

        if (!$this->make(RateLimiter::class)->hit('search:rl', $ip, 90, 60)) {
            header('Retry-After: 30');
            $this->json(['ok' => false, 'html' => '', 'total' => 0], 429);
            return;
        }

        $query = SearchQuery::fromArray($this->request()->query->all());

        if (!$query->isSearchable()) {
            $this->json(['ok' => true, 'q' => $query->text, 'html' => '', 'total' => 0]);
            return;
        }

        $found = $this->make(SearchService::class)->suggestions($query);
        $html = $this->make('view')->render('_search_suggestions.twig', [
            'q' => $query->text,
            'products' => $found['products'],
            'categories' => $found['categories'],
            'total' => $found['total'],
            'all_url' => '/search?' . http_build_query(['q' => $query->text], '', '&', PHP_QUERY_RFC3986),
        ]);

        $this->json(['ok' => true, 'q' => $query->text, 'html' => $html, 'total' => $found['total']]);
    }

    /** GET /opensearch.xml : lets a browser add the shop's search to its address bar. */
    public function opensearch()
    {
        $store = $this->make(StoreInfo::class);
        $name = htmlspecialchars(mb_substr($store->getName(), 0, 16), ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $long = htmlspecialchars($store->getName(), ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $template = htmlspecialchars($store->absoluteUrl('/search') . '?q={searchTerms}', ENT_XML1 | ENT_QUOTES, 'UTF-8');

        header('Content-Type: application/opensearchdescription+xml; charset=UTF-8');
        header('Cache-Control: public, max-age=86400');
        echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<OpenSearchDescription xmlns="http://a9.com/-/spec/opensearch/1.1/">'
            . "<ShortName>{$name}</ShortName><Description>{$long}</Description><InputEncoding>UTF-8</InputEncoding>"
            . "<Url type=\"text/html\" method=\"get\" template=\"{$template}\"/></OpenSearchDescription>";
    }

    /** @return array<int,array{value: string, url: string, active: bool}> */
    private function sorts(SearchQuery $query): array
    {
        $items = [];

        foreach (SearchQuery::SORTS as $sort) {
            $items[] = ['value' => $sort, 'url' => $this->url(['sort' => $sort === 'relevance' ? null : $sort, 'page' => null]), 'active' => $sort === $query->sort];
        }

        return $items;
    }

    private function pagination(int $page, int $pages): array
    {
        $numbers = array_unique(array_filter(array_merge([1, $pages], range(max(1, $page - 2), min($pages, $page + 2))), fn (int $n) => $n >= 1 && $n <= $pages));
        sort($numbers);

        return [
            'page' => $page,
            'pages' => $pages,
            'prev' => $page > 1 ? $this->url(['page' => $page - 1 > 1 ? $page - 1 : null]) : null,
            'next' => $page < $pages ? $this->url(['page' => $page + 1]) : null,
            'links' => array_map(fn (int $n) => ['page' => $n, 'url' => $this->url(['page' => $n > 1 ? $n : null]), 'current' => $n === $page], $numbers),
        ];
    }

    /** /search with the validated parameters of the current request, some of them replaced (null removes). */
    private function url(array $change): string
    {
        $query = SearchQuery::fromArray($this->request()->query->all());
        $params = ['q' => $query->text, 'sort' => $query->sort === 'relevance' ? null : $query->sort, 'category' => $query->categoryId ?: null, 'page' => $query->page > 1 ? $query->page : null];

        foreach ($change as $key => $value) {
            $params[$key] = $value;
        }

        $string = http_build_query(array_filter($params, fn ($v) => $v !== null && $v !== ''), '', '&', PHP_QUERY_RFC3986);

        return '/search' . ($string === '' ? '' : '?' . $string);
    }
}
