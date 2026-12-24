<?php

declare(strict_types=1);

/**
 * The storefront reads the translated texts: category tree, product cards, product page (brand, options, specifications),
 * SEO texts. It makes its own rows (names TRS ...) and removes them; run it on a development or test database.
 *   php tests/Translation/storefront_translations.php
 */

$app = require dirname(__DIR__, 2) . '/bootstrap/cron.php';

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Services\AttributeService;
use App\Services\BrandService;
use App\Services\CategoryCatalog;
use App\Services\ProductService;
use App\Services\SeoService;
use App\Services\StorefrontProductService;
use App\Support\LocalePolicy;
use App\Translation\ContentLocale;
use App\Translation\TranslationForm;
use App\Translation\TranslationInput;
use App\Translation\TranslationRepository;
use App\Translation\TranslationSchema;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\I18n\LocaleManager;

$pdo = Connection::getInstance();
$t = static fn (string $table): string => Connection::getQuotedTableName($table);

$failed = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . ($ok || $detail === '' ? '' : '  (' . $detail . ')') . "\n";
    $failed += $ok ? 0 : 1;
};

// A shop whose main language is Ukrainian and which offers Ukrainian, English and German; the visitor's language is switchable.
$policy = new class () extends LocalePolicy {
    public function __construct()
    {
    }

    public function defaultLocale(): string
    {
        return 'uk';
    }

    public function choices(): array
    {
        return ['uk', 'en', 'de'];
    }
};
$visitor = 'uk';
$inAdmin = false;
$repo = new TranslationRepository();
$form = new TranslationForm($repo, new TranslationInput(), $policy, new LocaleManager('uk', ['uk', 'en', 'de']));
$container = $app->getContainer();
\App\Search\SearchServiceProvider::register($app); // the cron bootstrap does not need the search, this test does
$container->singleton(TranslationForm::class, static fn () => $form);
// full closures with "use (&...)": an arrow function would keep the value the variable had when it was created
$container->instance(ContentLocale::class, new ContentLocale(
    static function () use (&$visitor): string {
        return $visitor;
    },
    static fn (): string => 'uk',
    static function () use (&$inAdmin): bool {
        return $inAdmin;
    }
));

$cleanup = static function () use ($pdo, $t): void {
    $pdo->exec('DELETE FROM ' . $t('products') . " WHERE name LIKE 'TRS%'");
    $pdo->exec('DELETE FROM ' . $t('attributes') . " WHERE name LIKE 'TRS%'");
    $pdo->exec('DELETE FROM ' . $t('attribute_groups') . " WHERE name LIKE 'TRS%'");
    $pdo->exec('DELETE FROM ' . $t('categories') . " WHERE name LIKE 'TRS%'");
    $pdo->exec('DELETE FROM ' . $t('brands') . " WHERE name LIKE 'TRS%'");
};
$cleanup();

try {
    // ---- data: a brand, a category tree, a group, a select attribute with two values, a product with a static and an option attribute
    $app->make(BrandService::class)->save(['name' => 'TRS Бренд', 'translations' => ['en' => ['name' => 'TRS Brand']]]);
    $brandId = (int) Brand::where('name', '=', 'TRS Бренд')->first()->id;

    $makeCategory = static function (string $name, string $slug, ?int $parent, array $translations) use ($repo): int {
        $category = new Category();
        $category->name = $name;
        $category->slug = $slug;
        $category->parent_id = $parent;
        $category->save();
        $repo->save(TranslationSchema::CATEGORY, (int) $category->id, $translations);

        return (int) $category->id;
    };
    $parentId = $makeCategory('TRS Бета', 'trs-beta', null, ['en' => ['name' => 'TRS Alpha']]);
    $childId = $makeCategory('TRS Дитина', 'trs-child', $parentId, ['en' => ['name' => 'TRS Child', 'meta_title' => 'TRS category title']]);
    $plainId = $makeCategory('TRS Без перекладу', 'trs-plain', null, []);

    $attributes = $app->make(AttributeService::class);
    $attributes->save(['name' => 'TRS Колір', 'code' => 'trs_colour', 'type' => 'select', 'group_id' => '__new', 'new_group' => 'TRS Група', 'sort_order' => '0', 'new_values' => "Червоний\nСиній",
        'translations' => ['en' => ['name' => 'TRS Colour']]]);
    $colour = \App\Models\Attribute::where('code', '=', 'trs_colour')->first();
    $colourId = (int) $colour->id;
    $valueRows = $attributes->valueRows($colourId);
    [$red, $blue] = [(int) $valueRows[0]['id'], (int) $valueRows[1]['id']];
    $values = [];

    foreach ($valueRows as $row) {
        $values[$row['id']] = ['label' => $row['label'], 'swatch' => '', 'sort_order' => (string) $row['sort_order']];
    }

    $attributes->save(['name' => 'TRS Колір', 'type' => 'select', 'group_id' => (string) $colour->group_id, 'sort_order' => '0', 'values' => $values, 'translations' => ['en' => ['name' => 'TRS Colour']],
        'value_translations' => [(string) $red => ['en' => 'Red'], (string) $blue => ['en' => 'Blue']]], \App\Models\Attribute::find($colourId));
    $repo->save(TranslationSchema::ATTRIBUTE_GROUP, (int) $colour->group_id, ['en' => ['name' => 'TRS Group']]);

    $service = $app->make(ProductService::class);
    $base = ['name' => 'TRS Товар', 'slug' => 'trs-product', 'brand_id' => (string) $brandId, 'category_id' => (string) $childId, 'price' => '10.00', 'stock' => '5', 'sku' => 'TRS-1',
        'description' => '<p>Опис</p>', 'meta_title' => 'Заголовок', 'attr' => [$colourId => ['on' => '1', 'value' => (string) $red]],
        'translations' => ['en' => ['name' => 'TRS Product', 'description' => '<p>Description</p>', 'meta_title' => 'TRS product title']]];
    $result = $service->save($base);
    $check('data: product saved', $result['product'] !== null, json_encode($result['errors']));
    $productId = (int) $result['product']->id;
    $other = $service->save(['name' => 'TRS Другий', 'slug' => 'trs-second', 'brand_id' => (string) $brandId, 'price' => '5.00', 'stock' => '1', 'sku' => 'TRS-2']);
    $otherId = (int) $other['product']->id;

    // an option attribute with an active SKU, put in directly
    $optionRows = static function () use ($pdo, $t, $productId, $colourId, $red, $blue): void {
        $pdo->exec('INSERT INTO ' . $t('product_attributes') . " (product_id, attribute_id, role, sort_order) VALUES ({$productId}, {$colourId}, 'option', 0) ON DUPLICATE KEY UPDATE role = 'option'");
        $pdo->exec('DELETE FROM ' . $t('product_attribute_choices') . " WHERE product_id = {$productId}");

        foreach ([$red, $blue] as $order => $valueId) {
            $pdo->exec('INSERT INTO ' . $t('product_option_values') . " (product_id, attribute_id, value_id, price_delta, sort_order) VALUES ({$productId}, {$colourId}, {$valueId}, 0, {$order})");
            $pdo->exec('INSERT INTO ' . $t('product_variants') . " (product_id, sku, options_hash, price, stock, is_active, sort_order) VALUES ({$productId}, 'TRS-OPT-{$valueId}', 'trs{$valueId}', 10, 3, 1, {$order})");
            $variantId = (int) $pdo->lastInsertId();
            $pdo->exec('INSERT INTO ' . $t('variant_option_values') . " (variant_id, product_id, attribute_id, value_id) VALUES ({$variantId}, {$productId}, {$colourId}, {$valueId})");
        }
    };

    $storefront = static fn (): StorefrontProductService => $app->make(StorefrontProductService::class);
    $products = static fn (): array => [Product::find($productId), Product::find($otherId)];

    // ---- main language: the original texts
    $visitor = 'uk';
    $cards = $storefront()->cards($products());
    $check('main language: original names', $cards[0]['name'] === 'TRS Товар' && $cards[1]['name'] === 'TRS Другий');
    $page = $storefront()->page(Product::find($productId));
    $check('main language: original brand and specification', $page['brand'] === 'TRS Бренд' && ($page['specs'][0]['group'] ?? '') === 'TRS Група' && $page['specs'][0]['items'][0]['name'] === 'TRS Колір' && $page['specs'][0]['items'][0]['value'] === 'Червоний', json_encode($page['specs']));

    // ---- English visitor
    $visitor = 'en';
    $cards = $storefront()->cards($products());
    $check('cards: translated name, plain description translated, a product without translation keeps the main text', $cards[0]['name'] === 'TRS Product' && $cards[0]['description'] === 'Description' && $cards[1]['name'] === 'TRS Другий', json_encode($cards));

    $page = $storefront()->page(Product::find($productId));
    $spec = $page['specs'][0] ?? [];
    $check('page: brand translated', $page['brand'] === 'TRS Brand', (string) $page['brand']);
    $check('page: specification group, attribute and value translated', ($spec['group'] ?? '') === 'TRS Group' && $spec['items'][0]['name'] === 'TRS Colour' && $spec['items'][0]['value'] === 'Red', json_encode($spec));

    // switch the colour to an option: the option groups and the SKU labels
    $pdo->exec('DELETE FROM ' . $t('product_attribute_choices') . " WHERE product_id = {$productId}");
    $optionRows();
    $page = $storefront()->page(Product::find($productId));
    $group = $page['options'][0] ?? [];
    $check('page: option group and its values translated', ($group['name'] ?? '') === 'TRS Colour' && array_column($group['values'] ?? [], 'label') === ['Red', 'Blue'], json_encode($group));
    // (the product keeps its old default SKU without options too: take one that has an option value)
    $variantId = (int) (array_values(array_filter($page['variants'], static fn (array $v): bool => $v['key'] !== ''))[0]['id'] ?? 0);
    $check('variant labels translated', $storefront()->variantLabels($variantId) === ['TRS Colour: Red'] || $storefront()->variantLabels($variantId) === ['TRS Colour: Blue'], json_encode($storefront()->variantLabels($variantId)));

    // ---- the category tree
    $catalog = $app->make(CategoryCatalog::class);
    $names = array_map(static fn (Category $c): string => (string) $c->name, $catalog->roots());
    $mine = array_values(array_filter($names, static fn (string $n): bool => str_starts_with($n, 'TRS')));
    $check('catalog: roots translated and sorted by the shown names', $mine === ['TRS Alpha', 'TRS Без перекладу'], json_encode($mine));
    $child = $catalog->find($childId);
    $check('catalog: child translated, URL unchanged (one slug for all languages)', (string) $child->name === 'TRS Child' && $catalog->url($child) === '/categories/trs-beta/trs-child', $catalog->url($child));
    $check('catalog: breadcrumbs translated', ($catalog->ancestors($child)[0]['name'] ?? '') === 'TRS Alpha');
    $check('catalog: category without translation keeps its name', (string) $catalog->find($plainId)->name === 'TRS Без перекладу');
    $check('catalog: sidebar translated', (string) $catalog->sidebar(null)[0]['category']->name !== '' && in_array('TRS Alpha', array_map(static fn (array $n): string => (string) $n['category']->name, $catalog->sidebar(null)), true));

    // ---- filters and sorting of the category page
    $filterService = $app->make(\App\Services\CatalogFilterService::class);
    $empty = \App\Catalog\FilterQuery::fromArray([]);
    $byName = \App\Catalog\FilterQuery::fromArray(['sort' => 'name']);
    $repo->save(TranslationSchema::BRAND, $brandId, ['en' => ['name' => 'TRS Brand']]);
    // two products in the category, whose order by name is opposite in the two languages
    $second = $service->save(['name' => 'TRS Яблуко', 'slug' => 'trs-apple', 'brand_id' => (string) $brandId, 'category_id' => (string) $childId, 'price' => '5.00', 'stock' => '0', 'sku' => 'TRS-3',
        'translations' => ['en' => ['name' => 'TRS Apple']]]);
    $secondId = (int) $second['product']->id;
    $pdo->exec('INSERT INTO ' . $t('product_facets') . " (product_id, attribute_id, value_id) VALUES ({$productId}, {$colourId}, {$blue}) ON DUPLICATE KEY UPDATE value_id = value_id");

    $pdo->exec('UPDATE ' . $t('attributes') . " SET is_filterable = 1 WHERE id = {$colourId}");

    $labels = static function (array $filters, string $kind): array {
        foreach ($filters as $filter) {
            if ($filter['kind'] === $kind) {
                return $filter;
            }
        }

        return [];
    };
    $found = $filterService->search([$childId], $byName)['products'];
    $check('sort by name: English order and names', array_map(static fn (Product $p): string => (string) $p->name, $found) === ['TRS Apple', 'TRS Product'], json_encode(array_map(static fn (Product $p): string => (string) $p->name, $found)));
    $filters = $filterService->filters([$childId], $empty);
    $check('filters: brand translated', ($labels($filters, 'brand')['options'][0]['label'] ?? '') === 'TRS Brand', json_encode($filters));
    $choice = $labels($filters, 'choice');
    $check('filters: attribute and value translated', ($choice['label'] ?? '') === 'TRS Colour' && in_array('Blue', array_column($choice['options'] ?? [], 'label'), true), json_encode($choice));

    // the same request in the main language must not get the English entry from the cache
    $visitor = 'uk';
    $filters = $filterService->filters([$childId], $empty);
    $check('filters: main language has its own cache entry', ($labels($filters, 'brand')['options'][0]['label'] ?? '') === 'TRS Бренд' && ($labels($filters, 'choice')['label'] ?? '') === 'TRS Колір', json_encode($filters));
    $found = $filterService->search([$childId], $byName)['products'];
    $check('sort by name: main language order', array_map(static fn (Product $p): string => (string) $p->name, $found) === ['TRS Товар', 'TRS Яблуко']);
    $visitor = 'en';

    // ---- SEO
    $seo = $app->make(SeoService::class);
    $check('seo: product title is the translated one', $seo->forProduct($app->make(\App\Translation\CatalogTranslator::class)->model(TranslationSchema::PRODUCT, Product::find($productId)))['title'] === 'TRS product title');
    $check('seo: category title is the translated one', $seo->forCategory($catalog->find($childId))['title'] === 'TRS category title');

    // ---- cart, checkout lines, comparison
    $pdo->exec('UPDATE ' . $t('product_variants') . " SET stock = 3 WHERE product_id = {$productId}");
    $variant = $storefront()->variantForCart($productId, $variantId);
    $check('cart: option labels are stored in the main language', str_starts_with((string) ($variant['labels'][0] ?? ''), 'TRS Колір: '), json_encode($variant));
    $item = ['product' => ['id' => $productId, 'name' => 'TRS Товар', 'description' => '<p>Опис</p>'], 'variant_id' => $variantId, 'options' => $variant['labels'], 'quantity' => 1];
    $line = ['product_id' => $productId, 'variant_id' => $variantId, 'name' => 'TRS Товар', 'options' => $variant['labels']];
    $cart = $app->make(\App\Cart\CartTranslator::class);
    $shown = $cart->cartItems([$item])[0];
    $check('cart: shown in the visitor language', $shown['product']['name'] === 'TRS Product' && str_starts_with($shown['options'][0], 'TRS Colour: ') && $shown['quantity'] === 1, json_encode($shown));
    $check('cart: the stored item is not changed', $item['product']['name'] === 'TRS Товар');
    $shownLine = $cart->checkoutLines([$line])[0];
    $check('checkout: lines shown translated', $shownLine['name'] === 'TRS Product' && str_starts_with($shownLine['options'][0], 'TRS Colour: '), json_encode($shownLine));
    $problems = $cart->problems([['key' => 'checkout_item_stock', 'params' => ['name' => 'TRS Товар', 'available' => 1]], ['key' => 'checkout_cart_empty', 'params' => []]], [$line]);
    $check('checkout: the name in a problem message is translated', $problems[0]['params']['name'] === 'TRS Product' && $problems[1]['params'] === [], json_encode($problems));
    $gone = $cart->cartItems([['product' => ['id' => 999999999, 'name' => 'Old'], 'variant_id' => 999999999, 'options' => ['A: b']]])[0];
    $check('cart: a product that is gone keeps what the cart holds', $gone['product']['name'] === 'Old' && $gone['options'] === ['A: b']);

    // the comparison shows a static attribute: the colour is bound as a specification of another product
    $pdo->exec('INSERT INTO ' . $t('product_attributes') . " (product_id, attribute_id, role, sort_order) VALUES ({$otherId}, {$colourId}, 'static', 0)");
    $pdo->exec('INSERT INTO ' . $t('product_attribute_choices') . " (product_id, attribute_id, value_id) VALUES ({$otherId}, {$colourId}, {$blue})");
    $table = $app->make(\App\Compare\CompareService::class)->table($products());
    $rowsByKind = [];

    foreach ($table['rows'] as $row) {
        $rowsByKind[$row['kind']][] = $row;
    }

    $attr = $rowsByKind['attr'][0] ?? [];
    $check('compare: cards, brand, attribute, group and value translated', $table['cards'][0]['name'] === 'TRS Product' && $rowsByKind['brand'][0]['values'][0] === 'TRS Brand'
        && ($attr['name'] ?? '') === 'TRS Colour' && ($attr['group'] ?? '') === 'TRS Group' && in_array('Blue', $attr['values'] ?? [], true), json_encode($table['rows']));

    // ---- price-list feeds: the same catalogue in the main language or in a chosen one
    $reader = new \App\Feed\FeedCatalogReader();
    $plain = $reader->chunk($productId - 1, 1)[0];
    $english = $reader->withLocale('en')->chunk($productId - 1, 1)[0];
    $option = static fn (array $row): array => array_values(array_filter($row['variants'], static fn (array $v): bool => $v['options'] !== []))[0]['options'][0];
    $check('feed: main language by default', $plain['name'] === 'TRS Товар' && $plain['brand'] === 'TRS Бренд' && $option($plain)['name'] === 'TRS Колір' && !array_key_exists('brand_key', $plain));
    $check('feed: product, brand, option and value translated', $english['name'] === 'TRS Product' && str_contains($english['description'], 'Description') && $english['brand'] === 'TRS Brand'
        && $option($english)['name'] === 'TRS Colour' && $option($english)['label'] === 'Red', json_encode($english));
    $categoryNames = static fn (\App\Feed\FeedCatalogReader $r): array => array_column($r->categories(), 'name', 'id');
    $check('feed: categories and attributes translated, missing ones kept', $categoryNames($reader->withLocale('en'))[$childId] === 'TRS Child' && $categoryNames($reader->withLocale('en'))[$plainId] === 'TRS Без перекладу'
        && $categoryNames($reader)[$childId] === 'TRS Дитина' && array_column($reader->withLocale('en')->attributes(), 'name', 'id')[$colourId] === 'TRS Colour');

    // ---- search: by the translated and by the main-language names, ranked and sorted by the name the visitor sees
    $engine = $app->make(\App\Search\ProductSearchInterface::class);
    $find = static function (string $text, string $sort = 'relevance') use ($engine): array {
        $found = $engine->search(\App\Search\SearchQuery::fromArray(['q' => $text, 'sort' => $sort]), [], 20);

        return array_map(static fn ($product): int => (int) $product->id, $found['products']);
    };
    $check('search: translated product name', $find('TRS Product') === [$productId], json_encode($find('TRS Product')));
    $check('search: main-language name still found', $find('TRS Товар') === [$productId]);
    $byCategory = $find('TRS Child');
    $byBrand = $find('TRS Brand');
    $check('search: translated category and brand', in_array($productId, $byCategory, true) && !in_array($otherId, $byCategory, true)
        && in_array($productId, $byBrand, true) && in_array($otherId, $byBrand, true), json_encode([$byCategory, $byBrand]));
    $check('search: words from two languages', $find('Product Бренд') === [$productId], json_encode($find('Product Бренд')));
    // shown names: "TRS Apple", "TRS Product", "TRS Другий" (in the main language the order is different)
    $sorted = $find('TRS Brand', 'name');
    $check('search: sorted by the shown name', $sorted === [$secondId, $productId, $otherId], json_encode($sorted));
    $categories = $engine->matchingCategoryIds(\App\Search\SearchQuery::fromArray(['q' => 'TRS Child']), 3);
    $check('search: category suggestion by the translated name', $categories === [$childId], json_encode($categories));
    $suggested = $app->make(\App\Search\SearchService::class)->suggestions(\App\Search\SearchQuery::fromArray(['q' => 'TRS Product']));
    $check('search: suggestion shows the translated name', ($suggested['products'][0]['name'] ?? '') === 'TRS Product' && $suggested['total'] === 1);
    $results = $app->make(\App\Search\SearchService::class)->results(\App\Search\SearchQuery::fromArray(['q' => 'TRS Child']), 1);
    $facets = array_column($results['categories'], 'name', 'id');
    $check('search: results page with paging and translated category names', $results['total'] === 2 && $results['pages'] === 2 && count($results['cards']) === 1
        && ($facets[$childId] ?? '') === 'TRS Child', json_encode([$results['total'], $facets]));
    $visitor = 'uk';
    $check('search: main language does not look at translations', $find('TRS Product') === []);
    $visitor = 'en';

    // ---- the admin panel and the main language never see translations
    $inAdmin = true;
    $check('admin: no translation applied', (string) $app->make(CategoryCatalog::class)->find($childId)->name === 'TRS Дитина' && $storefront()->cards($products())[0]['name'] === 'TRS Товар');
    $inAdmin = false;
    $visitor = 'uk';
    $check('main language: catalog original', (string) $app->make(CategoryCatalog::class)->find($childId)->name === 'TRS Дитина');

    // ---- a language without translations at all falls back to the main texts
    $visitor = 'de';
    $cards = $storefront()->cards($products());
    $page = $storefront()->page(Product::find($productId));
    $check('another language without texts: everything falls back to the main language', $cards[0]['name'] === 'TRS Товар' && $page['brand'] === 'TRS Бренд' && ($page['options'][0]['name'] ?? '') === 'TRS Колір');
} finally {
    $cleanup();
}

echo $failed === 0 ? "\nAll checks passed.\n" : "\n{$failed} check(s) FAILED.\n";
exit($failed === 0 ? 0 : 1);
