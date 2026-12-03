<?php

namespace App\Services;

/**
 * The pages of the storefront and the blocks each of them is built from (the structure of the admin "Appearance" settings).
 * A block is identified by "page.block"; the names come from the translation files: appearance_page_<page>, appearance_block_<page>_<block>.
 *
 * Per block: 'toggle' - the administrator may hide it; 'title' - the translation key of its standard heading
 * (the administrator may replace the heading, per language).
 */
final class AppearanceLayout
{
    /** page => block => options, in the order the blocks are shown on the page */
    public const PAGES = [
        'home' => [
            'top' => ['toggle' => true],
            'banners' => ['toggle' => true],
            'category_carousel' => ['toggle' => true, 'title' => 'category_carousel_title'],
            'popular_categories' => ['toggle' => true, 'title' => 'popular_categories_title'],
            'promo_sale' => ['toggle' => true, 'title' => 'promo_sale_title'],
            'promo_new' => ['toggle' => true, 'title' => 'promo_new_title'],
            'featured' => ['toggle' => true, 'title' => 'featured_products'],
            'bestsellers' => ['toggle' => true, 'title' => 'bestsellers_title'],
            'lists' => ['toggle' => true],
        ],
        'categories' => [
            'category_list' => ['toggle' => true],
            'catalog' => ['toggle' => true, 'title' => 'catalog_title'],
        ],
        'category' => [
            'subcategories' => ['toggle' => true, 'title' => 'subcategories'],
            'filters' => ['toggle' => true],
            'products' => ['toggle' => true],
        ],
        'product' => [
            // photos, price and the "add to cart" form: the product cannot be sold without them
            'gallery' => [],
            'description' => ['toggle' => true, 'title' => 'product_description'],
            'specs' => ['toggle' => true, 'title' => 'specifications'],
            'details' => ['toggle' => true, 'title' => 'details'],
            'similar' => ['toggle' => true, 'title' => 'similar_products'],
            'reviews' => ['toggle' => true, 'title' => 'reviews_title'],
        ],
    ];

    /** @return array{toggle?: bool, title?: string}|null */
    public static function block(string $key): ?array
    {
        [$page, $block] = array_pad(explode('.', $key, 2), 2, '');

        return self::PAGES[$page][$block] ?? null;
    }

    /** "page.block" => the number of the block on its page (1-based), for the anchors of the admin page */
    public static function position(string $key): int
    {
        [$page, $block] = array_pad(explode('.', $key, 2), 2, '');
        $index = array_search($block, array_keys(self::PAGES[$page] ?? []), true);

        return $index === false ? 1 : $index + 1;
    }

    /** @return array<int,array{key: string, title: string, hint: ?string, toggle: bool, has_title: bool}> */
    public static function blocks(): array
    {
        $out = [];

        foreach (self::PAGES as $page => $blocks) {
            foreach ($blocks as $block => $options) {
                $out[] = ['key' => $page . '.' . $block, 'toggle' => !empty($options['toggle']), 'has_title' => isset($options['title'])];
            }
        }

        return $out;
    }

    /** @return array<int,array{key: string, title: string, blocks: array<int,array{key: string, title: string, hint: ?string, toggle: bool, has_title: bool}>}> */
    public static function pages(callable $trans): array
    {
        $pages = [];

        foreach (self::PAGES as $page => $blocks) {
            $items = [];

            foreach ($blocks as $block => $options) {
                $key = 'appearance_block_' . $page . '_' . $block;
                $hint = $key . '_hint';
                $hintText = $trans($hint);

                $items[] = [
                    'key' => $page . '.' . $block,
                    'title' => $trans($key),
                    'hint' => $hintText !== $hint ? $hintText : null,
                    'toggle' => !empty($options['toggle']),
                    'has_title' => isset($options['title']),
                ];
            }

            $pages[] = ['key' => $page, 'title' => $trans('appearance_page_' . $page), 'blocks' => $items];
        }

        return $pages;
    }
}
