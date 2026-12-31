<?php

declare(strict_types=1);

/**
 * The attr_<code> columns of the product CSV on the database of .env. Makes its own rows (XATT) and removes them.
 *   php tests/Import/attributes.php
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
    foreach ($pdo->query("SELECT DISTINCT product_id FROM product_variants WHERE sku LIKE 'XATT-%'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $pdo->exec('DELETE FROM stock_movements WHERE variant_id IN (SELECT id FROM product_variants WHERE product_id = ' . (int) $id . ')');
        $pdo->exec('DELETE FROM products WHERE id = ' . (int) $id);
    }

    $pdo->exec("DELETE FROM attributes WHERE code LIKE 'xatt%'");
    $pdo->exec("DELETE FROM brands WHERE name LIKE 'XATT%'");
    $pdo->exec('DELETE FROM product_imports');
};
$cleanup();

$ids = [];

foreach (['color' => 'select', 'extras' => 'multiselect', 'waterproof' => 'boolean', 'screen-size' => 'number'] as $code => $type) {
    $pdo->prepare('INSERT INTO attributes (code, name, type, number_scale) VALUES (?, ?, ?, ?)')->execute(["xatt-{$code}", "XATT {$code}", $type, $type === 'number' ? 1 : 0]);
    $ids[$code] = (int) $pdo->lastInsertId();
}

$attributes = $app->make(ProductAttributeService::class);
$red = $attributes->addValue($ids['color'], 'Red');
$dir = sys_get_temp_dir() . '/xatt_' . bin2hex(random_bytes(4));
$path = tempnam(sys_get_temp_dir(), 'xatt');
$run = static function (string $csv, bool $import = true) use ($app, $dir, $path): array {
    $service = new ProductImportService($app->make(ProductRowImporter::class), $app->make(ImportImages::class), $dir);
    file_put_contents($path, $csv);
    $importId = (int) $service->create($path, 'x.csv', null, null)['import']['id'];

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
$values = static function (string $sku = 'XATT-1') use ($pdo, $attributes): array {
    $id = (int) $pdo->query('SELECT product_id FROM product_variants WHERE sku = ' . $pdo->quote($sku))->fetchColumn();

    return $attributes->valuesOf($id, $attributes->definitions());
};
$count = static fn (int $id): int => (int) $pdo->query("SELECT COUNT(*) FROM attribute_values WHERE attribute_id = {$id}")->fetchColumn();
$head = 'sku;name;price;brand;attr_xatt-color;attr_xatt-extras;attr_xatt-waterproof;attr_xatt-screen-size';

[$s] = $run("{$head}\nXATT-1;XATT one;10;XATT Brand;Green;Case|Cable;1;6,5\n", false);
$check('the check reports new values and writes none', $s['new_values_count'] === 3 && $count($ids['color']) === 1 && $count($ids['extras']) === 0, json_encode($s['new_values']));

[$s, $issues] = $run("{$head}\nXATT-1;XATT one;10;XATT Brand;red;Case|Cable;1;6,5\n");
$v = $values();
$check('a new product gets all types', $s['created'] === 1 && ($v[$ids['color']] ?? '') === (string) $red && count($v[$ids['extras']] ?? []) === 2 && ($v[$ids['waterproof']] ?? '') === '1' && ($v[$ids['screen-size']] ?? '') === '6.5', json_encode([$issues, $v]));

$run("sku;price\nXATT-1;11\n");
$check('a file without the columns keeps them', $values() == $v);
$run("sku;attr_xatt-color;attr_xatt-waterproof\nXATT-1;Blue;0\n");
$after = $values();
$check('filled cells change, the others stay', $count($ids['color']) === 2 && ($after[$ids['waterproof']] ?? '') === '0' && $after[$ids['extras']] == $v[$ids['extras']] && $after[$ids['color']] !== (string) $red, json_encode($after));
$run("sku;attr_xatt-extras\nXATT-1;-\n");
$check('"-" removes one attribute', !isset($values()[$ids['extras']]) && isset($values()[$ids['color']]));

foreach (['attr_xatt-none;x' => 'attr_xatt_none', 'attr_xatt-waterproof;yes' => 'attr_xatt_waterproof', 'attr_xatt-color;A|B' => 'attr_xatt_color', 'attr_xatt-screen-size;6.55' => 'attr_xatt_screen_size'] as $pair => $column) {
    [$head2, $cell] = explode(';', $pair, 2);
    [$s, $issues] = $run("sku;{$head2}\nXATT-1;{$cell}\n");
    $check("error: {$pair}", $s['failed'] === 1 && ($issues[0]['column'] ?? '') === $column, json_encode($issues));
}

[$s] = $run("sku;price;attr_xatt-color\nXATT-1;abc;Pink\n");
$check('a row with a mistake creates no value', $s['failed'] === 1 && $count($ids['color']) === 2);

// a new value in one row must not break the rows after it (the dictionary is read again)
foreach ([false, true] as $import) {
    $suffix = $import ? 'b' : 'a';
    [$s, $issues] = $run("sku;name;price;brand;attr_xatt-color;attr_xatt-waterproof\nXATT-N1{$suffix};XATT n1;5;XATT Brand;Teal{$suffix};1\nXATT-N2{$suffix};XATT n2;5;XATT Brand;;1\n", $import);
    $check('a row after a new value is fine (' . ($import ? 'import' : 'check') . ')', $s['failed'] === 0 && $s['created'] === 2, json_encode($issues));
}

$cleanup();
@unlink($path);
array_map('unlink', glob($dir . '/{*,.[!.]*}', GLOB_BRACE) ?: []);
@rmdir($dir);

echo $failed === 0 ? "OK\n" : "FAILED: {$failed}\n";
exit($failed === 0 ? 0 : 1);
