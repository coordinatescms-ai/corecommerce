<?php

declare(strict_types=1);

/**
 * Additional categories of a product on the database of .env: saving, the category page, its filters, search, counters,
 * the CSV column. Makes its own rows (XCAT) and removes them.
 *   php tests/Catalog/extra_categories.php
 */

$app = require dirname(__DIR__, 2) . '/bootstrap/cron.php';

use App\Catalog\ProductCategories;
use App\Import\ImportImages;
use App\Import\ProductImportService;
use App\Import\ProductRowImporter;
use App\Models\Product;
use App\Services\CategoryService;
use App\Services\ProductService;
use CoreCommerce\Core\Database\Connection;

$failed = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . ($ok || $detail === '' ? '' : '  (' . $detail . ')') . "\n";
    $failed += $ok ? 0 : 1;
};
$pdo = Connection::getInstance();
$cleanup = static function () use ($pdo): void {
    foreach ($pdo->query("SELECT DISTINCT product_id FROM product_variants WHERE sku LIKE 'XCAT-%'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $pdo->exec('DELETE FROM stock_movements WHERE variant_id IN (SELECT id FROM product_variants WHERE product_id = ' . (int) $id . ')');
        $pdo->exec('DELETE FROM products WHERE id = ' . (int) $id);
    }

    $pdo->exec("DELETE FROM categories WHERE slug LIKE 'xcat-%'");
    $pdo->exec("DELETE FROM brands WHERE name LIKE 'XCAT%'");
    $pdo->exec('DELETE FROM product_imports');
};
$cleanup();

$category = static function (string $name) use ($pdo): int {
    $pdo->prepare('INSERT INTO categories (name, slug) VALUES (?, ?)')->execute(["XCAT {$name}", 'xcat-' . strtolower($name)]);

    return (int) $pdo->lastInsertId();
};
[$main, $second, $third] = [$category('Main'), $category('Second'), $category('Third')];
$pdo->exec("INSERT INTO brands (name, slug) VALUES ('XCAT Brand', 'xcat-brand')");
$brand = (int) $pdo->lastInsertId();

$products = $app->make(ProductService::class);
$input = ['extra_category_ids' => ['', (string) $second, (string) $main]] + ['name' => 'XCAT product', 'sku' => 'XCAT-1', 'price' => '10', 'stock' => '3', 'brand_id' => (string) $brand, 'category_id' => (string) $main] + $products->emptyValues();
$result = $products->save($input);
$check('saved', $result['errors'] === [], json_encode($result['errors']));
$id = (int) $result['product']->id;
$check('the main category is not stored twice', ProductCategories::of($id) === [$second], json_encode(ProductCategories::of($id)));

$listed = static function (int $categoryId) use ($products): bool {
    return in_array('XCAT product', array_column(array_map(static fn ($p) => (array) $p, $products->list('XCAT', 1, 20, [$categoryId])['items'] ?? []), 'name'), true);
};
$found = static fn (int $categoryId): int => (int) $app->make(App\Services\CatalogFilterService::class)->search([$categoryId], new App\Catalog\FilterQuery())['total'];
$check('on the page of the main and of the additional category', $found($main) === 1 && $found($second) === 1 && $found($third) === 0);
$counts = ProductCategories::counts(true);
$check('counted in both, once each', ($counts[$main] ?? 0) === 1 && ($counts[$second] ?? 0) === 1 && !isset($counts[$third]), json_encode($counts));
$categories = new CategoryService(new App\Services\ImageUploader(PUBLIC_PATH . '/uploads'), $app->make(App\Translation\TranslationForm::class));
$check('admin counter', ($categories->productCounts()[$second] ?? 0) === 1);

$keep = $products->valuesOf(Product::find($id));
unset($keep['extra_category_ids']);
$products->save($keep, Product::find($id));
$check('a caller without the field keeps them', ProductCategories::of($id) === [$second]);
$bad = $products->save(['extra_category_ids' => ['999999999']] + $products->valuesOf(Product::find($id)), Product::find($id));
$check('an unknown category is an error', ($bad['errors']['extra_category_ids'] ?? '') === 'error_product_category_invalid');

// ---- the CSV column
$dir = sys_get_temp_dir() . '/xcat_' . bin2hex(random_bytes(4));
$service = new ProductImportService($app->make(ProductRowImporter::class), $app->make(ImportImages::class), $dir);
$path = tempnam(sys_get_temp_dir(), 'xcat');
$run = static function (string $csv) use ($service, $path): array {
    file_put_contents($path, $csv);
    $importId = (int) $service->create($path, 'x.csv', null, null)['import']['id'];

    do {
        $s = $service->step($importId);
    } while ($s['active']);

    $service->start($importId);

    do {
        $s = $service->step($importId);
    } while ($s['active']);

    return [$s, $service->issues($importId)];
};
$run("sku;extra_categories\nXCAT-1;XCAT Third|{$second}\n");
$check('import replaces the list (name and id)', ProductCategories::of($id) === [$second, $third], json_encode(ProductCategories::of($id)));
$run("sku;price\nXCAT-1;12\n");
$check('a file without the column keeps it', ProductCategories::of($id) === [$second, $third]);
[$s, $issues] = $run("sku;extra_categories\nXCAT-1;No such\n");
$check('unknown category: error of the column, nothing changed', $s['failed'] === 1 && $issues[0]['column'] === 'extra_categories' && ProductCategories::of($id) === [$second, $third], json_encode($issues));
$run("sku;extra_categories\nXCAT-1;0\n");
$check('0 removes them', ProductCategories::of($id) === []);

$run("sku;extra_categories\nXCAT-1;XCAT Third\n");
$check('a category with only additional links can be deleted', $categories->delete(App\Models\Category::find($third)) === null && ProductCategories::of($id) === []);

$cleanup();
@unlink($path);
array_map('unlink', glob($dir . '/{*,.[!.]*}', GLOB_BRACE) ?: []);
@rmdir($dir);

echo $failed === 0 ? "OK\n" : "FAILED: {$failed}\n";
exit($failed === 0 ? 0 : 1);
