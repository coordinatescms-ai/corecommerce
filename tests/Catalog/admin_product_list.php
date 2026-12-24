<?php

declare(strict_types=1);

/**
 * The product list of the admin panel: search, category filter and page size. Uses the database of .env, makes its own
 * rows (names that start with TRLIST) and removes them at the end; run it on a development or test database.
 *   php tests/Catalog/admin_product_list.php
 */

$tree = dirname(__DIR__, 2);
require_once $tree . '/config.php';
$app = require $tree . '/bootstrap/cron.php';

use App\Services\ProductService;
use CoreCommerce\Core\Database\Connection;

$pdo = Connection::getInstance();
$t = static fn (string $table): string => Connection::getQuotedTableName($table);
$failed = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . ($ok || $detail === '' ? '' : '  (' . $detail . ')') . "\n";
    $failed += $ok ? 0 : 1;
};
$cleanup = static function () use ($pdo, $t): void {
    $pdo->exec('DELETE FROM ' . $t('products') . " WHERE name LIKE 'TRLIST%'");
    $pdo->exec('DELETE FROM ' . $t('categories') . " WHERE name LIKE 'TRLIST%'");
};
$cleanup();

try {
    $pdo->exec('INSERT INTO ' . $t('categories') . " (name, slug) VALUES ('TRLIST A', 'trlist-a')");
    $first = (int) $pdo->lastInsertId();
    $insert = $pdo->prepare('INSERT INTO ' . $t('products') . ' (name, slug, price, category_id) VALUES (?, ?, 1, ?)');

    for ($i = 1; $i <= 23; $i++) {
        $insert->execute(["TRLIST {$i}", "trlist-{$i}", $i <= 21 ? $first : null]);
    }

    $products = $app->make(ProductService::class);
    $list = $products->list('TRLIST', 1);
    $check('default page size', $list['per_page'] === 20 && count($list['rows']) === 20 && $list['pages'] === 2 && $list['total'] === 23);
    $list = $products->list('TRLIST', 1, 50);
    $check('a chosen page size', count($list['rows']) === 23 && $list['pages'] === 1);
    $check('an unknown page size falls back to the default', $products->list('TRLIST', 1, 100000)['per_page'] === 20);
    $check('category', $products->list('TRLIST', 1, 50, [$first])['total'] === 21);
    $check('without a category', $products->list('TRLIST', 1, 50, [])['total'] === 2);
    $check('category without search', $products->list('', 1, 50, [$first])['total'] === 21);
    $check('a page after the last one shows the last one', $products->list('TRLIST', 9, 20, [$first])['page'] === 2);
} finally {
    $cleanup();
}

echo $failed === 0 ? "\nAll checks passed.\n" : "\n{$failed} checks failed.\n";
exit($failed === 0 ? 0 : 1);
