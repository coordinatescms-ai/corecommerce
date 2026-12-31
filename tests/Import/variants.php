<?php

declare(strict_types=1);

/**
 * Products with options in the product CSV ("group" + "opt_<code>") on the database of .env. Makes its own rows (XVAR).
 *   php tests/Import/variants.php
 */

$app = require dirname(__DIR__, 2) . '/bootstrap/cron.php';

use App\Import\ImportImages;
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
$cleanup = static function () use ($pdo): void {
    foreach ($pdo->query("SELECT DISTINCT product_id FROM product_variants WHERE sku LIKE 'XVAR-%'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $pdo->exec('DELETE FROM stock_movements WHERE variant_id IN (SELECT id FROM product_variants WHERE product_id = ' . (int) $id . ')');
        $pdo->exec('DELETE FROM products WHERE id = ' . (int) $id);
    }

    $pdo->exec("DELETE FROM attributes WHERE code LIKE 'xvar%'");
    $pdo->exec("DELETE FROM brands WHERE name LIKE 'XVAR%'");
    $pdo->exec('DELETE FROM product_imports');
};
$cleanup();

$ids = [];

foreach (['color', 'size'] as $code) {
    $pdo->prepare("INSERT INTO attributes (code, name, type) VALUES (?, ?, 'select')")->execute(["xvar-{$code}", "XVAR {$code}"]);
    $ids[$code] = (int) $pdo->lastInsertId();
}

$attributes = $app->make(ProductAttributeService::class);
$attributes->addValue($ids['color'], 'Red');
$attributes->addValue($ids['size'], 'S');
$attributes->addValue($ids['size'], 'M');
$dir = sys_get_temp_dir() . '/xvar_' . bin2hex(random_bytes(4));
$path = tempnam(sys_get_temp_dir(), 'xvar');
$run = static function (string $csv, bool $import = true) use ($app, $dir, $path): array {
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

    if ($import) {
        $service->start($importId);

        do {
            $s = $service->step($importId);
        } while ($s['active']);
    }

    $issues = $service->issues($importId);
    $service->discard($importId);

    return [$s, $issues];
};
$skus = static function () use ($pdo): array {
    $rows = $pdo->query("SELECT sku, price, old_price, stock, is_active, product_id FROM product_variants WHERE sku LIKE 'XVAR-%' ORDER BY sku")->fetchAll(PDO::FETCH_ASSOC);

    return array_column($rows, null, 'sku');
};
$line = static fn (array $v, string $sku): string => isset($v[$sku]) ? (float) $v[$sku]['price'] . '/' . (float) $v[$sku]['old_price'] . '/' . $v[$sku]['stock'] . '/' . $v[$sku]['is_active'] : '-';
$state = static fn (array $v): string => implode(' ', array_map(static fn (string $s): string => $s . '=' . $line($v, $s), array_keys($v)));
$products = static fn (): int => (int) $pdo->query("SELECT COUNT(DISTINCT product_id) FROM product_variants WHERE sku LIKE 'XVAR-%'")->fetchColumn();
$values = static fn (int $id): int => (int) $pdo->query("SELECT COUNT(*) FROM attribute_values WHERE attribute_id = {$id}")->fetchColumn();
$head = 'sku;group;name;brand;price;old_price;stock;opt_xvar-color;opt_xvar-size';
$file = "{$head}\nXVAR-RS;g1;XVAR shirt;XVAR Brand;10;15;1;Red;S\nXVAR-RM;g1;;;12;17;2;Red;M\nXVAR-BS;g1;;;11;16;3;Blue;S\n";

[$s, $issues] = $run($file, false);
$check('check: counted per row, new value listed, nothing written', $s['created'] === 3 && $s['failed'] === 0 && $s['new_values_count'] === 1 && $products() === 0 && $values($ids['color']) === 1, json_encode([$s, $issues]));

[$s, $issues] = $run($file);
$v = $skus();
$check('one product with its SKUs', $s['created'] === 3 && $products() === 1 && $line($v, 'XVAR-RS') === '10/15/1/1' && $line($v, 'XVAR-RM') === '12/17/2/1' && $line($v, 'XVAR-BS') === '11/16/3/1', $state($v) . json_encode($issues));
$all = $pdo->query('SELECT price, is_active FROM product_variants WHERE product_id = ' . (int) ($v['XVAR-RS']['product_id'] ?? 0))->fetchAll(PDO::FETCH_ASSOC);
$check('the combination that is not in the file is switched off', count($all) === 4 && array_sum(array_column($all, 'is_active')) == 3, json_encode($all));

$before = $skus();
[$s] = $run($file);
$check('the same file again changes nothing', $s['updated'] === 3 && $skus() == $before, $state($skus()));

$run("sku;group;stock\nXVAR-RM;g1;9\n");
$check('one row changes only its SKU', $line($skus(), 'XVAR-RM') === '12/17/9/1' && $line($skus(), 'XVAR-RS') === '10/15/1/1', $state($skus()));

$run("sku;group;price\nXVAR-RS;g1;20\nXVAR-RM;g1;22\nXVAR-BS;g1;21\n");
$v = $skus();
$check('new prices of all SKUs; the old price stays while it is higher', (float) $v['XVAR-RS']['price'] === 20.0 && (float) $v['XVAR-RM']['price'] === 22.0 && $v['XVAR-RS']['old_price'] === null, $state($v));

$run("sku;group;price;opt_xvar-color;opt_xvar-size\nXVAR-RS;g1;;;\nXVAR-BM;g1;23;Blue;M\n");
$v = $skus();
$check('a new SKU of a missing combination takes its place', (float) ($v['XVAR-BM']['price'] ?? 0) === 23.0 && (int) $v['XVAR-BM']['is_active'] === 1 && $products() === 1, $state($v));

[$s, $issues] = $run("sku;group;price\nXVAR-RM;g1;30\n");
$check('a price that breaks the surcharges is an error', $s['failed'] === 1 && $skus() == $v, json_encode($issues));

[$s, $issues] = $run("{$head}\nXVAR-X1;g2;XVAR cap;XVAR Brand;10;;1;Red;S\nXVAR-X2;g2;;;12;;1;Red;M\nXVAR-X3;g2;;;11;;1;Green;S\nXVAR-X4;g2;;;99;;1;Green;M\n");
$check('a full grid with impossible prices: nothing is created', $s['failed'] === 4 && $products() === 1 && $values($ids['color']) === 2 && $issues[0]['column'] === 'price', json_encode($issues));

[$s, $issues] = $run("{$head}\nXVAR-X1;g2;XVAR cap;XVAR Brand;10;;x;Red;S\nXVAR-X2;g2;;;12;;1;Red;M\n");
$check('a wrong stock is reported in its row and stops the group', $s['failed'] === 2 && $products() === 1 && $issues[0]['column'] === 'stock' && (int) $issues[0]['line'] === 2, json_encode($issues));

[$s] = $run("sku;group\nA;g1\nB;g2\nC;g1\n");
$check('rows of a group must follow each other', $s['ok'] === false && $s['error'] === 'import_error_group_split', json_encode($s));

$run("sku;price\nXVAR-RS;1\n");
$check('a SKU without group keeps its price', (float) $skus()['XVAR-RS']['price'] === 20.0);

// a group that crosses the 50-row part of the file
$many = "{$head}\n";

for ($i = 0; $i < 48; $i++) {
    $many .= "XVAR-S{$i};;XVAR single {$i};XVAR Brand;5;;0;;\n";
}

for ($i = 0; $i < 6; $i++) {
    $many .= "XVAR-G{$i};g9;XVAR big;XVAR Brand;" . (10 + $i) . ";;0;Red;Size{$i}\n";
}

$many .= "XVAR-last;;XVAR last;XVAR Brand;5;;0;;\n";
[$s, $issues] = $run($many);
$v = $skus();
$big = count(array_unique(array_map(static fn (int $i) => $v["XVAR-G{$i}"]['product_id'] ?? "?{$i}", range(0, 5))));
$check('a group on the border of two parts stays one product', $s['failed'] === 0 && $big === 1 && isset($v['XVAR-last']) && $s['processed'] === 55, json_encode([$s['processed'], $s['failed'], $big, $issues]));

$pdo->prepare("INSERT INTO attributes (code, name, type) VALUES ('xvar-washable', 'XVAR washable', 'boolean')")->execute();
$washable = (int) $pdo->lastInsertId();
[$s, $issues] = $run("sku;group;name;brand;price;cost;attr_xvar-washable;opt_xvar-color\nXVAR-A1;g5;XVAR attr;XVAR Brand;12,50;3;1;Red\nXVAR-A2;g5;;;13,75;4;;Blue\n");
$v = $skus();
$id = (int) ($v['XVAR-A1']['product_id'] ?? 0);
$skuCosts = $app->make(App\Services\VariantService::class);
$costs = array_column($skuCosts->formState($id), 'cost', 'sku');
$check('static attribute, cost and decimal comma in a group', (float) ($v['XVAR-A2']['price'] ?? 0) === 13.75 && ($attributes->valuesOf($id, $attributes->definitions())[$washable] ?? '') === '1' && (float) ($costs['XVAR-A1'] ?? 0) === 3.0 && (float) ($costs['XVAR-A2'] ?? 0) === 4.0, json_encode([$issues, $costs]));
[$s, $issues] = $run("sku;group;attr_xvar-color\nXVAR-A1;g5;Red\n");
$check('an option cannot be set as a static attribute', $s['failed'] === 1 && $issues[0]['code'] === 'import_error_attribute_is_option', json_encode($issues));

$cleanup();
@unlink($path);
array_map('unlink', glob($dir . '/{*,.[!.]*}', GLOB_BRACE) ?: []);
@rmdir($dir);

echo $failed === 0 ? "OK\n" : "FAILED: {$failed}\n";
exit($failed === 0 ? 0 : 1);
