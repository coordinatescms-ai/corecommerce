<?php

declare(strict_types=1);

/**
 * CatalogFilterService::filters() with the cache gives exactly what it gives without it (miss, hit, other filters, other category).
 * Throw-away SQLite catalogue. With the argument --digest it only prints a digest of all the widgets, so the OLD tree (no cache)
 * and the new one can be compared:  php tests/Support/catalog_filters_cache.php <tree> --digest
 */

$tree = rtrim(realpath((string) ($argv[1] ?? '.')) ?: '', '/');
$digestOnly = in_array('--digest', $argv, true);
define('BASE_PATH', $tree);
require $tree . '/vendor/autoload.php';

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec(<<<'SQL'
CREATE TABLE products (id INTEGER PRIMARY KEY, category_id INT, brand_id INT, price TEXT, stock INT);
CREATE TABLE brands (id INTEGER PRIMARY KEY, name TEXT);
CREATE TABLE attributes (id INTEGER PRIMARY KEY, name TEXT, type TEXT, unit TEXT, number_scale INT, sort_order INT, is_filterable INT);
CREATE TABLE attribute_values (id INTEGER PRIMARY KEY, attribute_id INT, label TEXT, swatch TEXT, sort_order INT);
CREATE TABLE product_facets (product_id INT, attribute_id INT, value_id INT DEFAULT 0, value_number REAL);
CREATE TABLE product_categories (product_id INT, category_id INT);
INSERT INTO brands VALUES (1,'Acme'),(2,'Zed');
INSERT INTO attributes VALUES (1,'Color','select',NULL,0,1,1),(2,'Weight','number','kg',2,2,1),(3,'Waterproof','boolean',NULL,0,3,1);
INSERT INTO attribute_values VALUES (1,1,'Red','#f00',1),(2,1,'Blue',NULL,2);
SQL);

for ($i = 1; $i <= 60; $i++) {
    $pdo->prepare('INSERT INTO products VALUES (?,?,?,?,?)')->execute([$i, $i % 3 + 1, $i % 4 === 0 ? null : $i % 2 + 1, number_format(10 + $i * 3.3, 2, '.', ''), $i % 5 === 0 ? 0 : $i]);
    $pdo->prepare('INSERT INTO product_facets VALUES (?,?,?,?)')->execute([$i, 1, $i % 2 + 1, null]);
    $pdo->prepare('INSERT INTO product_facets VALUES (?,?,?,?)')->execute([$i, 2, 0, 0.5 + $i / 10]);

    if ($i % 3 === 0) {
        $pdo->prepare('INSERT INTO product_facets VALUES (?,?,?,?)')->execute([$i, 3, 0, 1]);
    }
}

$ref = new ReflectionClass(CoreCommerce\Core\Database\Connection::class);
$ref->getProperty('instance')->setValue(null, $pdo);
$ref->getProperty('config')->setValue(null, ['prefix' => '']);

/** A cache like the real ones: the value goes through JSON. */
$cache = new class implements App\Support\Cache\CacheInterface {
    public array $data = [];
    public int $writes = 0;
    public function get(string $key, mixed $default = null): mixed { return array_key_exists($key, $this->data) ? json_decode($this->data[$key], true) : $default; }
    public function has(string $key): bool { return isset($this->data[$key]); }
    public function set(string $key, mixed $value, int $ttlSeconds): void { $this->writes++; $this->data[$key] = json_encode($value); }
    public function delete(string $key): void { unset($this->data[$key]); }
    public function clear(): void { $this->data = []; }
    public function remember(string $key, int $ttlSeconds, callable $compute): mixed { if ($this->has($key)) { return $this->get($key); } $v = $compute(); if ($v !== null) { $this->set($key, $v, $ttlSeconds); } return $v; }
};

$class = App\Services\CatalogFilterService::class;
$service = (new ReflectionClass($class))->getConstructor() !== null ? new $class($cache) : new $class();
$queries = [
    [],
    ['in_stock' => '1'],
    ['brand' => ['1']],
    ['a' => [1 => ['1']], 'price_min' => '20', 'price_max' => '150'],
    ['f' => [3 => '1'], 'n' => [2 => ['min' => '1', 'max' => '4']]],
];
$fail = 0;
$report = static function (string $what, bool $ok) use (&$fail, $digestOnly): void { if ($digestOnly) { return; } echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n"; $ok || $fail++; };

$expected = [];

foreach ([[1, 2, 3], [1], [2, 3]] as $ci => $categories) {
    foreach ($queries as $qi => $get) {
        $q = App\Catalog\FilterQuery::fromArray($get);
        $first = $service->filters($categories, $q);   // miss: computed and stored
        $writes = $cache->writes;
        $second = $service->filters($categories, $q);  // hit
        $report("cat#$ci query#$qi hit equals miss and writes nothing", $first === $second && $cache->writes === $writes && $first !== []);
        $expected[$ci][$qi] = $first;
    }
}

if ($digestOnly) {
    echo md5((string) json_encode($expected)), "\n";
    exit(0);
}

// the same query with another sort / page uses the same entry; another filter or category another one
$q = App\Catalog\FilterQuery::fromArray(['sort' => 'price_asc', 'page' => '3']);
$before = $cache->writes;
$service->filters([1, 2, 3], $q);
$report('sort and page do not make a new entry', $cache->writes === $before);
$report('different category ids order uses the same entry', $service->filters([3, 2, 1], App\Catalog\FilterQuery::fromArray([])) === $expected[0][0] && $cache->writes === $before);
$report('empty category list gives []', $service->filters([], App\Catalog\FilterQuery::fromArray([])) === []);

// the cache is cleared: the data is read again (the stock changed meanwhile)
$pdo->exec('UPDATE products SET stock = 0');
$report('hit shows the old counters until the cache is cleared', $service->filters([1, 2, 3], App\Catalog\FilterQuery::fromArray(['in_stock' => '1'])) === $expected[0][1]);
$cache->clear();
$fresh = $service->filters([1, 2, 3], App\Catalog\FilterQuery::fromArray(['in_stock' => '1']));
$report('after clear the counters are fresh', $fresh !== $expected[0][1]);

echo $fail === 0 ? "ALL OK\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
