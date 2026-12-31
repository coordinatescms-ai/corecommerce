<?php

declare(strict_types=1);

/**
 * Export -> import round trip on the database of .env. Makes its own rows (XEXP).
 *   php tests/Import/export.php
 */

$app = require dirname(__DIR__, 2) . '/bootstrap/cron.php';

use App\Import\ImportImages;
use App\Import\ProductExporter;
use App\Import\ProductImportService;
use App\Import\ProductRowImporter;
use App\Services\ProductAttributeService;
use CoreCommerce\Core\Database\Connection;

$failed = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . ($ok || $detail === '' ? '' : '  (' . $detail . ')') . "\n";
    $failed += $ok ? 0 : 1;
};
$pdo = Connection::getInstance();
$mine = "SELECT product_id FROM product_variants WHERE sku LIKE 'XEXP-%'";
$productIds = static fn (): array => array_map('intval', array_unique($pdo->query($mine . ' ORDER BY product_id')->fetchAll(PDO::FETCH_COLUMN)));
$cleanup = static function () use ($pdo, $productIds): void {
    foreach ($productIds() as $id) {
        $pdo->exec('DELETE FROM stock_movements WHERE variant_id IN (SELECT id FROM product_variants WHERE product_id = ' . $id . ')');
        $pdo->exec('DELETE FROM products WHERE id = ' . $id);
    }

    $pdo->exec("DELETE FROM attributes WHERE code LIKE 'xexp%'");
    $pdo->exec("DELETE FROM categories WHERE name LIKE 'XEXP%' ORDER BY id DESC");
    $pdo->exec("DELETE FROM brands WHERE name LIKE 'XEXP%'");
    $pdo->exec('DELETE FROM product_imports');
};
$cleanup();

$ids = [];

foreach (['color' => 'select', 'size' => 'select', 'use' => 'multiselect', 'power' => 'number', 'eco' => 'boolean'] as $code => $type) {
    $pdo->prepare('INSERT INTO attributes (code, name, type, number_scale) VALUES (?, ?, ?, ?)')->execute(["xexp-{$code}", "XEXP {$code}", $type, $type === 'number' ? 2 : 0]);
    $ids[$code] = (int) $pdo->lastInsertId();
}

$attributes = $app->make(ProductAttributeService::class);

foreach (['color' => ['Red', 'Blue'], 'size' => ['S', 'M'], 'use' => ['Home', 'Travel']] as $code => $labels) {
    foreach ($labels as $label) {
        $attributes->addValue($ids[$code], $label);
    }
}

$category = static function (string $name, ?int $parent) use ($pdo): void {
    $pdo->prepare('INSERT INTO categories (name, slug, parent_id) VALUES (?, ?, ?)')->execute([$name, strtolower(str_replace(' ', '-', $name)) . '-' . bin2hex(random_bytes(3)), $parent]);
};
$category('XEXP Root', null);
$root = (int) $pdo->lastInsertId();
$category('XEXP Child', $root);
$category('XEXP Other', null);

$dir = sys_get_temp_dir() . '/xexp_' . bin2hex(random_bytes(4));
$path = tempnam(sys_get_temp_dir(), 'xexp');
$run = static function (string $csv) use ($app, $dir, $path): array {
    $service = new ProductImportService($app->make(ProductRowImporter::class), $app->make(ImportImages::class), $dir);
    file_put_contents($path, $csv);
    $created = $service->create($path, 'x.csv', null, null);

    if (!$created['ok']) {
        return [$created, []];
    }

    $importId = (int) $created['import']['id'];

    do {
        $s = $service->step($importId);
    } while ($s['active']);

    $service->start($importId);

    do {
        $s = $service->step($importId);
    } while ($s['active'] && ($s['photos']['total'] ?? 0) === 0);

    $issues = $service->issues($importId);
    $service->discard($importId);

    return [$s, $issues];
};

// products: one with every column, one with options
[$s, $issues] = $run(
    "sku;group;name;brand;price;old_price;stock;cost;category;extra_categories;description;slug;weight;length;width;height;meta_title;meta_description;attr_xexp-use;attr_xexp-power;attr_xexp-eco;opt_xexp-color;opt_xexp-size\n"
    . "XEXP-1;;XEXP lamp;XEXP Brand;19,90;25;7;11,5;XEXP Root > XEXP Child;XEXP Other;\"<p>First line</p>\n<p>Second; line</p>\";xexp-lamp;0,194;12,5;3;4;=Sale;-50% now;Home|Travel;1,50;0;;\n"
);
[$s2, $issues2] = $run(
    "sku;group;name;brand;price;old_price;stock;cost;opt_xexp-color;opt_xexp-size\nXEXP-RS;g;XEXP shirt;XEXP Brand;10;15;1;4;Red;S\nXEXP-RM;g;;;12;17;2;5;Red;M\nXEXP-BS;g;;;11;16;3;;Blue;S\n"
);
$check('the test products are created', count($productIds()) === 2, json_encode([$s, $issues, $s2, $issues2]));

// the first name holds quotes and a semicolon
$pdo->prepare('UPDATE products SET name = ?, meta_title = ? WHERE slug = ?')->execute(['XEXP "lamp"; big', '=Sale', 'xexp-lamp']);
$lamp = (int) $pdo->query("SELECT product_id FROM product_variants WHERE sku = 'XEXP-1'")->fetchColumn();
$pdo->prepare('INSERT INTO product_images (product_id, filename, is_main, sort_order) VALUES (?, ?, 1, 0)')->execute([$lamp, str_repeat('ab', 16)]);

$codes = array_column($app->make(\App\Translation\TranslationForm::class)->languages(), 'code');
$suffix = $codes !== [] ? str_replace('-', '_', $codes[0]) : '';

if ($suffix !== '') {
    [$s] = $run("sku;name_{$suffix};description_{$suffix}\nXEXP-1;Translated lamp;Translated text\n");
    $check('a translation is stored', $s['updated'] === 1);
}

$snapshot = static function () use ($pdo, $productIds): array {
    $in = implode(',', $productIds());
    $queries = [
        'products' => "SELECT * FROM products WHERE id IN ({$in}) ORDER BY id",
        'variants' => "SELECT * FROM product_variants WHERE product_id IN ({$in}) ORDER BY product_id, sku",
        'attributes' => "SELECT product_id, attribute_id, role FROM product_attributes WHERE product_id IN ({$in}) ORDER BY 1, 2",
        'choices' => "SELECT product_id, attribute_id, value_id FROM product_attribute_choices WHERE product_id IN ({$in}) ORDER BY 1, 2, 3",
        'categories' => "SELECT * FROM product_categories WHERE product_id IN ({$in}) ORDER BY product_id, category_id",
        'images' => "SELECT * FROM product_images WHERE product_id IN ({$in}) ORDER BY id",
    ];
    $out = [];

    foreach ($queries as $name => $sql) {
        $out[$name] = array_map(static fn (array $r): array => array_diff_key($r, ['updated_at' => 1]), $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC));
    }

    $out['values'] = (int) $pdo->query('SELECT COUNT(*) FROM attribute_values')->fetchColumn();

    return $out;
};
$differences = static function (array $a, array $b): string {
    foreach ($a as $name => $rows) {
        if ($rows !== $b[$name]) {
            return $name . ': ' . json_encode($rows) . ' -> ' . json_encode($b[$name]);
        }
    }

    return '';
};
$exporter = $app->make(ProductExporter::class);
$before = $snapshot();

foreach ([';', ','] as $delimiter) {
    $files = $exporter->export($productIds(), $delimiter, 'http://shop.test');
    $csv = (string) file_get_contents($files[0]);
    array_map('unlink', $files);
    [$s, $issues] = $run($csv);
    $check("'{$delimiter}': imported back without mistakes and warnings", $s['updated'] === 4 && $s['failed'] === 0 && $s['warnings'] === 0 && ($s['photos']['total'] ?? 0) === 0, json_encode([$s, $issues]) . "\n" . $csv);
    $check("'{$delimiter}': nothing changed", $differences($before, $snapshot()) === '', $differences($before, $snapshot()));
}

$check('a text that a spreadsheet would run is protected in the file', str_contains($csv, "'=Sale") && str_contains($csv, "'-50% now"));
$check('the translation is in the file', $suffix === '' || str_contains($csv, 'Translated lamp'));
$check('photo address, category path', str_contains($csv, 'http://shop.test/uploads/products/original/' . str_repeat('ab', 16) . '.webp') && str_contains($csv, 'XEXP Root > XEXP Child'));

// into an "empty" shop: the same file creates the same products
$pdo->exec('DELETE FROM product_images WHERE product_id = ' . $lamp);
$shape = static function () use ($pdo, $productIds): array {
    $in = implode(',', $productIds());

    return [
        $pdo->query("SELECT name, slug, description, meta_title, meta_description, price, old_price, stock, weight_kg, length_cm, category_id, brand_id FROM products WHERE id IN ({$in}) ORDER BY slug")->fetchAll(PDO::FETCH_ASSOC),
        $pdo->query("SELECT sku, price, old_price, stock, is_active FROM product_variants WHERE product_id IN ({$in}) AND is_active = 1 ORDER BY sku")->fetchAll(PDO::FETCH_ASSOC),
    ];
};
$original = $shape();
$files = $exporter->export($productIds(), ';', 'http://shop.test');
$csv = preg_replace('#http://shop\.test/uploads\S*?\.webp#', '', (string) file_get_contents($files[0]));
array_map('unlink', $files);

foreach ($productIds() as $id) {
    $pdo->exec('DELETE FROM stock_movements WHERE variant_id IN (SELECT id FROM product_variants WHERE product_id = ' . $id . ')');
    $pdo->exec('DELETE FROM products WHERE id = ' . $id);
}

[$s, $issues] = $run($csv);
$check('a shop without these products: they are created the same', $s['created'] === 4 && $s['failed'] === 0 && $shape() === $original, json_encode([$s, $issues, $original, $shape()]));

// splitting a large catalogue
$files = $exporter->export($productIds(), ';', 'http://shop.test', 8388608, 2);
$counts = array_map(static fn (string $f): int => substr_count((string) file_get_contents($f), 'XEXP-'), $files);
$check('split into files with the header each; a product stays whole', count($files) === 2 && str_starts_with((string) file_get_contents($files[1]), "\xEF\xBB\xBFsku;") && in_array(3, $counts, true), json_encode($counts));
array_map('unlink', $files);

$cleanup();
@unlink($path);
echo $failed === 0 ? "OK\n" : "FAILED: {$failed}\n";
exit($failed === 0 ? 0 : 1);
