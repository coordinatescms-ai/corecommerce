<?php

declare(strict_types=1);

/**
 * Translations of the catalogue (core: schema, input cleaning, repository, SQL pieces, model overlay), on the database of
 * .env (it must hold the tables of database/schema.sql or database/corecommerce.sql). It makes its own rows (names that
 * start with TRTEST) and removes them at the end; run it on a development or test database, never on a live shop.
 *   php tests/Translation/catalog_translations.php
 */

$tree = dirname(__DIR__, 2);
require_once $tree . '/config.php';

use App\Models\Brand;
use App\Translation\CatalogTranslator;
use App\Translation\ContentLocale;
use App\Translation\TranslatedColumns;
use App\Translation\TranslationInput;
use App\Translation\TranslationRepository;
use App\Translation\TranslationSchema;
use App\Translation\TranslationSql;
use CoreCommerce\Core\Database\Connection;

Connection::configure($config['database']);
$pdo = Connection::getInstance();

$failed = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . ($ok || $detail === '' ? '' : '  (' . $detail . ')') . "\n";
    $failed += $ok ? 0 : 1;
};
$throws = static function (callable $fn): bool {
    try {
        $fn();
    } catch (\InvalidArgumentException) {
        return true;
    }

    return false;
};

// ---- schema
$check('locale codes', TranslationSchema::isLocale('en') && TranslationSchema::isLocale('pt-br') && !TranslationSchema::isLocale("en' OR '1'='1") && !TranslationSchema::isLocale('') && !TranslationSchema::isLocale('EN'));
$check('every entity has a definition', count(TranslationSchema::entities()) === 9 && TranslationSchema::fields('attribute') === ['name', 'unit']);
$check('unknown entity is refused', $throws(static fn () => TranslationSchema::definition('users')));

// ---- input cleaning
$input = new TranslationInput();
$out = $input->clean(TranslationSchema::PRODUCT, [
    'en' => ['name' => "  Red \n  shoes ", 'description' => '<p>Hello</p><script>alert(1)</script>', 'meta_title' => '', 'meta_description' => str_repeat('x', 501)],
    'uk' => ['name' => 'Main language must be ignored'],
    'de' => ['name' => 'Not enabled'],
    'ro' => ['name' => "bad \xC3\x28 utf8"],
], ['en', 'uk', 'ro'], 'uk');
$check('input: one line text is tidied', ($out['rows']['en']['name'] ?? '') === 'Red shoes', json_encode($out['rows']));
$check('input: description is sanitized', !str_contains((string) $out['rows']['en']['description'], 'script') && str_contains((string) $out['rows']['en']['description'], 'Hello'));
$check('input: empty becomes null', $out['rows']['en']['meta_title'] === null);
$check('input: too long is reported', ($out['errors']['en.meta_description']['code'] ?? '') === 'translation_error_too_long' && ($out['errors']['en.meta_description']['params']['max'] ?? 0) === 500);
$check('input: main and not enabled languages are ignored', !isset($out['rows']['uk']) && !isset($out['rows']['de']));
$check('input: invalid UTF-8 becomes null', $out['rows']['ro']['name'] === null);
$check('input: not an array is ignored', $input->clean(TranslationSchema::BRAND, 'x', ['en'], 'uk')['rows'] === []);
$text = $input->clean(TranslationSchema::CATEGORY, ['en' => ['description' => "a\r\n\r\n\r\n\r\nb"]], ['en'], 'uk');
$check('input: plain text keeps paragraphs', $text['rows']['en']['description'] === "a\n\nb");

// ---- rows of the test
$brandTable = Connection::getQuotedTableName('brands');
$categoryTable = Connection::getQuotedTableName('categories');
$cleanup = static function () use ($pdo, $brandTable, $categoryTable): void {
    $pdo->exec("DELETE FROM {$brandTable} WHERE name LIKE 'TRTEST%'");
    $pdo->exec("DELETE FROM {$categoryTable} WHERE name LIKE 'TRTEST%'");
};
$cleanup();

try {
    $pdo->exec("INSERT INTO {$brandTable} (name, slug) VALUES ('TRTEST Brand', 'trtest-brand'), ('TRTEST Plain', 'trtest-plain')");
    $brand = (int) $pdo->query("SELECT id FROM {$brandTable} WHERE slug = 'trtest-brand'")->fetchColumn();
    $plain = (int) $pdo->query("SELECT id FROM {$brandTable} WHERE slug = 'trtest-plain'")->fetchColumn();
    $pdo->exec("INSERT INTO {$categoryTable} (name, slug, description) VALUES ('TRTEST Category', 'trtest-category', 'Main description')");
    $category = (int) $pdo->query("SELECT id FROM {$categoryTable} WHERE slug = 'trtest-category'")->fetchColumn();

    // ---- repository
    $repo = new TranslationRepository();
    $repo->save(TranslationSchema::BRAND, $brand, ['en' => ['name' => 'TRTEST Brand EN'], 'de' => ['name' => 'TRTEST Marke']]);
    $found = $repo->find(TranslationSchema::BRAND, $brand);
    $check('repository: saved and read back', ($found['en']['name'] ?? '') === 'TRTEST Brand EN' && ($found['de']['name'] ?? '') === 'TRTEST Marke', json_encode($found));

    $repo->save(TranslationSchema::BRAND, $brand, ['en' => ['name' => 'TRTEST Brand EN 2']]);
    $found = $repo->find(TranslationSchema::BRAND, $brand);
    $check('repository: update, other language untouched', ($found['en']['name'] ?? '') === 'TRTEST Brand EN 2' && ($found['de']['name'] ?? '') === 'TRTEST Marke');

    $repo->save(TranslationSchema::BRAND, $brand, ['de' => ['name' => null]]);
    $check('repository: all fields empty removes the language', !isset($repo->find(TranslationSchema::BRAND, $brand)['de']));
    $repo->save(TranslationSchema::BRAND, $brand, ['xx yy' => ['name' => 'bad']]);
    $check('repository: bad language code is skipped', array_keys($repo->find(TranslationSchema::BRAND, $brand)) === ['en']);

    $repo->save(TranslationSchema::CATEGORY, $category, ['en' => ['name' => 'TRTEST Category EN', 'description' => null, 'meta_title' => '', 'meta_description' => null]]);
    $many = $repo->findMany(TranslationSchema::CATEGORY, [$category, 999999999], 'en');
    $check('repository: empty fields left out, missing records absent', array_keys($many) === [$category] && $many[$category] === ['name' => 'TRTEST Category EN'], json_encode($many));
    $repo->save(TranslationSchema::CATEGORY, $category, ['en' => ['name' => 'TRTEST Category EN', 'description' => 'Descr EN']]);
    $check('repository: memo is cleared by save', ($repo->findMany(TranslationSchema::CATEGORY, [$category], 'en')[$category]['description'] ?? '') === 'Descr EN');
    $check('repository: bad language gives nothing', $repo->findMany(TranslationSchema::CATEGORY, [$category], "en'--") === []);

    // ---- SQL pieces
    $plainCols = new TranslatedColumns(TranslationSchema::BRAND, 'b', 'bt', null);
    $check('sql: without language the column is plain and there is no join', $plainCols->join() === '' && $plainCols->col('name') === 'b.name');
    $cols = new TranslatedColumns(TranslationSchema::BRAND, 'b', 'bt', 'en');
    $stmt = $pdo->query("SELECT b.id, {$cols->col('name')} AS name FROM {$brandTable} b {$cols->join()} WHERE b.id IN ({$brand}, {$plain}) ORDER BY b.id");
    $names = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'name', 'id');
    $check('sql: translated name, fallback to the main language', ($names[$brand] ?? '') === 'TRTEST Brand EN 2' && ($names[$plain] ?? '') === 'TRTEST Plain', json_encode($names));
    $check('sql: bad language is refused', $throws(static fn () => new TranslatedColumns(TranslationSchema::BRAND, 'b', 'bt', "en' OR '1'='1")));
    $check('sql: bad alias is refused', $throws(static fn () => new TranslatedColumns(TranslationSchema::BRAND, 'b; DROP', 'bt', 'en')) && $throws(static fn () => new TranslatedColumns(TranslationSchema::BRAND, 'b', 'b', 'en')));
    $check('sql: unknown field is refused', $throws(static fn () => $cols->col('slug')));

    // ---- the language of the request
    $make = static fn (string $current, string $default, bool $admin): ContentLocale => new ContentLocale(static fn (): string => $current, static fn (): string => $default, static fn (): bool => $admin);
    $check('locale: other than the main one', $make('en', 'uk', false)->locale() === 'en');
    $check('locale: main language needs nothing', $make('uk', 'uk', false)->locale() === null);
    $check('locale: admin panel needs nothing', $make('en', 'uk', true)->locale() === null);
    $check('locale: invalid code needs nothing', $make("e'n", 'uk', false)->locale() === null);
    $sql = new TranslationSql($make('en', 'uk', false));
    $check('sql service: language of the request, or a chosen one', $sql->for(TranslationSchema::BRAND, 'b', 'bt')->locale() === 'en' && $sql->for(TranslationSchema::BRAND, 'b', 'bt', 'de')->locale() === 'de');

    // ---- overlay of loaded records
    $translator = new CatalogTranslator($repo, $make('en', 'uk', false));
    $models = $translator->models(TranslationSchema::BRAND, Brand::whereIn('id', [$brand, $plain])->get());
    $byId = [];

    foreach ($models as $m) {
        $byId[(int) $m->id] = (string) $m->name;
    }

    $check('overlay: models', ($byId[$brand] ?? '') === 'TRTEST Brand EN 2' && ($byId[$plain] ?? '') === 'TRTEST Plain', json_encode($byId));
    $rows = $translator->rows(TranslationSchema::CATEGORY, [['id' => $category, 'title' => 'TRTEST Category', 'x' => 1]], ['name' => 'title']);
    $check('overlay: rows use the map', $rows[0]['title'] === 'TRTEST Category EN' && $rows[0]['x'] === 1 && !isset($rows[0]['name']), json_encode($rows));
    $admin = new CatalogTranslator($repo, $make('en', 'uk', true));
    $check('overlay: nothing in the admin panel', $admin->rows(TranslationSchema::CATEGORY, [['id' => $category, 'name' => 'TRTEST Category']], ['name' => 'name'])[0]['name'] === 'TRTEST Category');
    $check('overlay: empty list and null model', $translator->models(TranslationSchema::BRAND, []) === [] && $translator->model(TranslationSchema::BRAND, null) === null);

    // ---- deleting a record deletes its translations
    $pdo->exec("DELETE FROM {$brandTable} WHERE id = {$brand}");
    $translationTable = Connection::getQuotedTableName('brand_translations');
    $check('cascade: translations go with the record', (int) $pdo->query("SELECT COUNT(*) FROM {$translationTable} WHERE brand_id = {$brand}")->fetchColumn() === 0);
} finally {
    $cleanup();
}

echo $failed === 0 ? "\nAll checks passed.\n" : "\n{$failed} check(s) FAILED.\n";
exit($failed === 0 ? 0 : 1);
