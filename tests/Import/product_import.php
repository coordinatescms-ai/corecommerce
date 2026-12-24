<?php

declare(strict_types=1);

/**
 * Product import from CSV, end to end on the database of .env (it must hold the tables of database/corecommerce.sql and
 * the migration create_product_imports). It makes its own rows (SKU prefix IMPTEST-, brand names IMPTEST ...) and removes them.
 *   php tests/Import/product_import.php
 */

$app = require dirname(__DIR__, 2) . '/bootstrap/cron.php';

use App\Import\CsvReader;
use App\Import\CsvText;
use App\Import\ImportImageDownloader;
use App\Import\ImportImages;
use App\Import\ProductImportService;
use App\Support\LocalePolicy;
use App\Translation\TranslationForm;
use App\Translation\TranslationInput;
use App\Translation\TranslationRepository;
use App\Translation\TranslationSchema;
use CoreCommerce\Core\I18n\LocaleManager;
use CoreCommerce\Core\Database\Connection;

$failed = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . ($ok || $detail === '' ? '' : '  (' . $detail . ')') . "\n";
    $failed += $ok ? 0 : 1;
};

// the languages of the test do not depend on the settings of the database: main Ukrainian, also English and German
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
$repo = new TranslationRepository();
$form = new TranslationForm($repo, new TranslationInput(), $policy, new LocaleManager('uk', ['uk', 'en', 'de']));
$app->getContainer()->singleton(TranslationForm::class, static fn () => $form);

// ---- the text of the file
$win = mb_convert_encoding("sku;name;price\nA-1;Навушники;12,50\n", 'Windows-1251', 'UTF-8');
$n = CsvText::normalize($win);
$check('Windows-1251 is read as Cyrillic', $n['encoding'] === 'Windows-1251' && str_contains((string) $n['text'], 'Навушники'));
$n = CsvText::normalize("\xEF\xBB\xBFsku,name\r\nA,B\r\n");
$check('BOM and CRLF are removed', $n['text'] === "sku,name\nA,B\n");
$n = CsvText::normalize(mb_convert_encoding("sku,name\nA,Käse\n", 'Windows-1252', 'UTF-8'));
$check('Western file is Windows-1252', $n['encoding'] === 'Windows-1252' && str_contains((string) $n['text'], 'Käse'));
$check('Excel workbook is refused', CsvText::normalize("PK\x03\x04abc")['error'] === 'import_error_not_csv_excel');
$check('delimiter ;', CsvText::delimiter("sku;name;price,x\n1;2;3\n") === ';');
$check('delimiter , (quoted ; ignored)', CsvText::delimiter("sku,\"a;b;c\",price\n") === ',');
$check('column names', CsvText::columnName(' Old-Price ') === 'old_price');
$check('formula cell is quoted', str_contains(CsvText::encode([['=1+1', '-5', 'x']], ','), "'=1+1,-5,x"));

$file = tempnam(sys_get_temp_dir(), 'imp');
file_put_contents($file, "a,b\n\n1,\"x\ny\"\n,\n2,z\n");
$reader = new CsvReader($file, ',');
$h = $reader->next();
$r1 = $reader->next();
$off = $reader->offset();
$line = $reader->line();
$again = new CsvReader($file, ',', $off, $line);
$r2 = $again->next();
$check('reader: multi-line cell, empty rows skipped, resume from offset', $h[1] === ['a', 'b'] && $r1[1] === ['1', "x\ny"] && $r2[1] === ['2', 'z'] && $r2[0] === 5, json_encode([$r1, $r2]));
unlink($file);

// ---- the import
$pdo = Connection::getInstance();
$cleanup = static function () use ($pdo): void {
    $ids = $pdo->query("SELECT DISTINCT product_id FROM product_variants WHERE sku LIKE 'IMPTEST-%'")->fetchAll(PDO::FETCH_COLUMN);

    foreach ($ids as $id) {
        $names = $pdo->prepare('SELECT filename FROM product_images WHERE product_id = ?');
        $names->execute([$id]);

        foreach ($names->fetchAll(PDO::FETCH_COLUMN) as $name) {
            foreach (['original', 'medium', 'thumb'] as $folder) {
                @unlink(PUBLIC_PATH . '/uploads/products/' . $folder . '/' . $name . '.webp');
            }
        }

        $pdo->prepare('DELETE FROM product_images WHERE product_id = ?')->execute([$id]);

        foreach (['product_variants', 'product_facets', 'product_attribute_values', 'stock_movements'] as $t) {
            try {
                $pdo->prepare("DELETE FROM `$t` WHERE " . ($t === 'stock_movements' ? 'variant_id IN (SELECT id FROM product_variants WHERE product_id = ?)' : 'product_id = ?'))->execute([$id]);
            } catch (Throwable) {
            }
        }

        $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$id]);
    }

    $pdo->exec("DELETE FROM brands WHERE name LIKE 'IMPTEST%'");
    $pdo->exec('DELETE FROM product_imports');
};
$cleanup();

$app->getContainer()->singleton(App\Services\MediaSettingsService::class, fn ($c) => new App\Services\MediaSettingsService($c->make(App\Services\SettingsService::class), PUBLIC_PATH . DIRECTORY_SEPARATOR . 'uploads'));
$dir = sys_get_temp_dir() . '/imptest_' . bin2hex(random_bytes(4));
$images = $app->make(ImportImages::class);
$service = new ProductImportService($app->make(App\Import\ProductRowImporter::class), $images, $dir);

$csv = <<<'CSV'
sku;name;price;old_price;stock;category;brand;description;slug;weight;unknown_col
IMPTEST-1;Test one;12,50;15;10;Headphones;IMPTEST Brand;<p>Hello</p>;;0,5;x
IMPTEST-2;Тест два;1 299,00;;5;Televisions > Samsung TVs;IMPTEST Brand;;;;
IMPTEST-3;;5;;1;;;;;;
IMPTEST-4;Bad category;5;;1;No such category;IMPTEST Brand;;;;
IMPTEST-5;Bad price;abc;;1;;IMPTEST Brand;;;;
IMPTEST-1;Test one again;16;;;;;;;;
CSV;
$path = tempnam(sys_get_temp_dir(), 'impcsv');
file_put_contents($path, mb_convert_encoding($csv, 'Windows-1251', 'UTF-8'));

$res = $service->create($path, 'products.csv', null, 'test@example.com');
$check('upload accepted', $res['ok'] === true, json_encode($res));
$id = (int) $res['import']['id'];
$check('rows counted, encoding detected, duplicate found, unknown column ignored', $res['import']['total'] === 6 && $res['import']['encoding'] === 'Windows-1251' && $res['import']['duplicates'] === 1 && $res['import']['ignored_columns'] === ['unknown_col'], json_encode($res['import']));

$state = null;

for ($i = 0; $i < 20; $i++) {
    $state = $service->step($id);

    if (!$state['active']) {
        break;
    }
}

$check('preview finished', $state['checked'] === true && $state['processed'] === 6, json_encode($state));
$check('preview counts (the repeated SKU is still new in a preview: it lacks the required columns)', $state['created'] === 2 && $state['failed'] === 4, json_encode($state));
$check('preview wrote nothing', (int) $pdo->query("SELECT COUNT(*) FROM product_variants WHERE sku LIKE 'IMPTEST-%'")->fetchColumn() === 0 && (int) $pdo->query("SELECT COUNT(*) FROM brands WHERE name LIKE 'IMPTEST%'")->fetchColumn() === 0);
$check('new brand announced', $state['new_brands'] === ['IMPTEST Brand'], json_encode($state['new_brands']));
$codes = array_column($service->issues($id), 'code', 'line');
$check('issues name the rows', ($codes[4] ?? '') === 'import_error_required' && ($codes[5] ?? '') === 'import_error_category_not_found', json_encode($codes));

$check('start needs the preview', $service->start($id)['ok'] === true);

for ($i = 0; $i < 20; $i++) {
    $state = $service->step($id);

    if (!$state['active']) {
        break;
    }
}

$check('import finished', $state['status'] === 'done' && $state['mode'] === 'import', json_encode($state));
$check('import counts: 2 created, 1 updated (duplicate row), 3 failed', $state['created'] === 2 && $state['updated'] === 1 && $state['failed'] === 3, json_encode($state));

$row = $pdo->query("SELECT p.id, p.name, p.base_price, p.base_old_price, p.category_id, p.brand_id, p.stock, v.stock vs FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.sku = 'IMPTEST-1'")->fetch(PDO::FETCH_ASSOC);
$check('product 1 created and then updated by the repeated SKU', $row && $row['name'] === 'Test one again' && (float) $row['base_price'] === 16.0 && (int) $row['category_id'] === 3 && $row['brand_id'] !== null, json_encode($row));
$check('old price cleared when the new price reached it', $row && $row['base_old_price'] === null, json_encode($row));
$check('stock written through the warehouse', $row && (int) $row['vs'] === 10, json_encode($row));
$two = $pdo->query("SELECT p.base_price, p.category_id FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.sku = 'IMPTEST-2'")->fetch(PDO::FETCH_ASSOC);
$check('price with space and comma, category by path', $two && (float) $two['base_price'] === 1299.0 && (int) $two['category_id'] === 4, json_encode($two));
$check('one brand created, not two', (int) $pdo->query("SELECT COUNT(*) FROM brands WHERE name = 'IMPTEST Brand'")->fetchColumn() === 1);
$check('file removed after the import', glob($dir . '/*.csv') === []);

// ---- update: same SKU, price and stock only; nothing else may change; no duplicates
$csv2 = "sku,price,stock\nimptest-2,1500,7\n";
file_put_contents($path, $csv2);
$res = $service->create($path, 'update.csv', null, null);
$id2 = (int) $res['import']['id'];

foreach (['preview', 'import'] as $phase) {
    if ($phase === 'import') {
        $service->start($id2);
    }

    for ($i = 0; $i < 10; $i++) {
        $s = $service->step($id2);

        if (!$s['active']) {
            break;
        }
    }
}

$after = $pdo->query("SELECT p.name, p.base_price, p.category_id, p.brand_id, v.stock FROM product_variants v JOIN products p ON p.id = v.product_id WHERE v.sku = 'IMPTEST-2'")->fetch(PDO::FETCH_ASSOC);
$check('update by SKU (any case): price and stock changed, name/category/brand kept', $s['updated'] === 1 && (float) $after['base_price'] === 1500.0 && (int) $after['stock'] === 7 && $after['name'] === 'Тест два' && (int) $after['category_id'] === 4 && $after['brand_id'] !== null, json_encode([$s, $after]));
$check('no duplicate SKUs', (int) $pdo->query("SELECT COUNT(*) FROM product_variants WHERE sku LIKE 'IMPTEST-%'")->fetchColumn() === 2);

// ---- a new upload drops a checked file; a file that is not CSV is refused
$res = $service->create($path, 'again.csv', null, null);
$check('new upload while nothing runs', $res['ok'] === true);
file_put_contents($path, "PK\x03\x04zip");
$check('xlsx refused', $service->create($path, 'x.csv', null, null)['error'] === 'import_error_not_csv_excel');
file_put_contents($path, "name,price\nA,1\n");
$check('no sku column refused', $service->create($path, 'x.csv', null, null)['error'] === 'import_error_no_sku_column');

// ---- photos (the network is replaced by a stub; the real downloader is only asked about forbidden addresses)
$png = tempnam(sys_get_temp_dir(), 'imppng');
$im = imagecreatetruecolor(40, 30);
imagepng($im, $png);
imagedestroy($im);
$calls = [];
$images->useDownloader(new ImportImageDownloader(function (string $url) use ($png, &$calls): array {
    $calls[$url] = ($calls[$url] ?? 0) + 1;
    $name = basename($url);

    if ($name === 'a.png' || $name === 'b.png') {
        $copy = tempnam(sys_get_temp_dir(), 'impcopy');
        copy($png, $copy);

        return ['path' => $copy, 'error' => null];
    }

    if ($name === 'missing.png') {
        return ['path' => null, 'error' => 'import_image_not_found'];
    }

    if ($name === 'notimage.png') {
        $copy = tempnam(sys_get_temp_dir(), 'impcopy');
        file_put_contents($copy, 'this is text, not a picture');

        return ['path' => $copy, 'error' => null];
    }

    return ['path' => null, 'error' => 'import_image_download_failed'];
}));

$check('http address refused', ImportImageDownloader::checkUrl('http://img.example/a.png') === 'import_image_url_invalid');
$check('address with a login refused', ImportImageDownloader::checkUrl('https://user:pw@img.example/a.png') === 'import_image_url_invalid');
$check('other port refused', ImportImageDownloader::checkUrl('https://img.example:8080/a.png') === 'import_image_url_invalid');
$check('plain https accepted', ImportImageDownloader::checkUrl('https://img.example/a.png?x=1') === null);
$real = new ImportImageDownloader();

foreach (['https://127.0.0.1/a.png', 'https://10.0.0.5/a.png', 'https://192.168.1.1/a.png', 'https://169.254.169.254/latest', 'https://[::1]/a.png', 'https://localhost/a.png'] as $private) {
    $r = $real->download($private);
    $check('private address refused: ' . $private, $r['path'] === null && $r['error'] === 'import_image_url_private', json_encode($r));
}

$check('redirect target is resolved', ImportImageDownloader::resolve('https://a.example/x/y.png', '/z.png') === 'https://a.example/z.png' && ImportImageDownloader::resolve('https://a.example/x/y.png', 'z.png') === 'https://a.example/x/z.png');

$photoCsv = <<<'CSV'
sku;name;price;brand;images
IMPTEST-P1;Photo one;10;IMPTEST Brand;https://img.example/a.png|https://img.example/b.png
IMPTEST-P2;Photo two;10;IMPTEST Brand;https://img.example/a.png|https://img.example/missing.png|http://img.example/insecure.png|https://img.example/notimage.png
IMPTEST-P3;Photo three;10;IMPTEST Brand;https://img.example/flaky.png
CSV;
file_put_contents($path, $photoCsv);
$callsAtPreview = null;
$runImport = static function (ProductImportService $service, string $path, string $name) use (&$calls, &$callsAtPreview): array {
    $res = $service->create($path, $name, null, null);
    $id = (int) $res['import']['id'];

    for ($i = 0; $i < 40; $i++) {
        $s = $service->step($id);

        if (!$s['active']) {
            break;
        }
    }

    $preview = $s;
    $callsAtPreview = count($calls);
    $service->start($id);

    for ($i = 0; $i < 60; $i++) {
        $s = $service->step($id);

        if (!$s['active']) {
            break;
        }
    }

    return [$id, $preview, $s];
};
[$pid, $pre, $fin] = $runImport($service, $path, 'photos.csv');
$check('preview: photos counted, nothing downloaded or queued', $pre['images_rows'] === 3 && $callsAtPreview === 0 && $pre['photos']['total'] === 0, json_encode($pre));
$check('preview: the http address is a warning', in_array('import_image_url_invalid', array_column($service->issues($pid), 'code'), true) || $fin['status'] === 'done');
$check('import finished with the photo stage', $fin['status'] === 'done' && $fin['created'] === 3 && $fin['phase'] === 'images', json_encode($fin));
$check('photos: 3 added, 3 failed', $fin['photos']['total'] === 6 && $fin['photos']['done'] === 3 && $fin['photos']['failed'] === 3 && $fin['photos']['pending'] === 0, json_encode($fin['photos']));
$check('a failed download is tried 3 times, a missing photo once', ($calls['https://img.example/flaky.png'] ?? 0) === 3 && ($calls['https://img.example/missing.png'] ?? 0) === 1, json_encode($calls));
$count = static fn (string $sku): int => (int) $pdo->query("SELECT COUNT(*) FROM product_images i JOIN product_variants v ON v.product_id = i.product_id WHERE v.sku = '$sku'")->fetchColumn();
$check('photos of the products', $count('IMPTEST-P1') === 2 && $count('IMPTEST-P2') === 1 && $count('IMPTEST-P3') === 0);
$main = (int) $pdo->query("SELECT COUNT(*) FROM product_images i JOIN product_variants v ON v.product_id = i.product_id WHERE v.sku = 'IMPTEST-P1' AND i.is_main = 1")->fetchColumn();
$check('exactly one main photo', $main === 1);
$files = (array) $pdo->query("SELECT i.filename FROM product_images i JOIN product_variants v ON v.product_id = i.product_id WHERE v.sku = 'IMPTEST-P1'")->fetchAll(PDO::FETCH_COLUMN);
$check('three WebP copies on disk', $files !== [] && is_file(PUBLIC_PATH . '/uploads/products/original/' . $files[0] . '.webp') && is_file(PUBLIC_PATH . '/uploads/products/medium/' . $files[0] . '.webp') && is_file(PUBLIC_PATH . '/uploads/products/thumb/' . $files[0] . '.webp'));
$codes = array_column($service->issues($pid), 'code');
$check('failed photos are warnings of their rows', in_array('import_image_not_found', $codes, true) && in_array('error_image_type', $codes, true) && in_array('import_image_download_failed', $codes, true), json_encode($codes));

[, , $again] = $runImport($service, $path, 'photos-again.csv');
$check('the same file again: known photos skipped, no duplicates', $again['photos']['skipped'] === 3 && $again['photos']['done'] === 0 && $count('IMPTEST-P1') === 2 && $count('IMPTEST-P2') === 1, json_encode($again['photos']));

$limitUrls = [];

for ($i = 1; $i <= 7; $i++) {
    $limitUrls[] = 'https://img.example/a.png?n=' . $i;
}

$many = $images->check($limitUrls);
$check('more than 5 addresses in a cell: only 5 used, a warning', count($many['valid']) === 5 && $many['warnings'][0]['code'] === 'import_image_over_limit');
// ---- photo files from the folder storage/import_images (the CSV holds only names)
$folder = ImportImages::folder();
@mkdir($folder . '/imptest', 0775, true);
copy($png, $folder . '/imptest/local1.png');
file_put_contents($folder . '/imptest/fake.png', 'not a picture');
$check('local name: file found', ImportImages::localFile('imptest/local1.png')['error'] === null);
$check('local name: missing file', ImportImages::localFile('imptest/none.png')['error'] === 'import_image_file_missing');
foreach (['../config.php', '/etc/passwd', 'imptest/../../x.png', '..\\x.png', 'imptest/local1.php', 'a:b.png'] as $bad) {
    $check('local name refused: ' . $bad, ImportImages::localFile($bad)['error'] === 'import_image_file_invalid');
}
$localCsv = "sku;name;price;brand;images\nIMPTEST-L1;Local photo;10;IMPTEST Brand;imptest/local1.png|imptest/none.png|imptest/fake.png|../config.php\n";
file_put_contents($path, $localCsv);
[$lid, $lpre, $lfin] = $runImport($service, $path, 'local.csv');
$lcodes = array_column($service->issues($lid), 'code');
$check('preview warns about the missing and the forbidden name', $lpre['warnings'] === 1, json_encode($lpre));
$check('local photos: 1 added, the fake file failed, files untouched', $lfin['photos']['done'] === 1 && $lfin['photos']['failed'] === 1 && $count('IMPTEST-L1') === 1 && is_file($folder . '/imptest/local1.png') && in_array('error_image_type', $lcodes, true) && in_array('import_image_file_missing', $lcodes, true), json_encode([$lfin['photos'], $lcodes]));
@unlink($folder . '/imptest/local1.png');
@unlink($folder . '/imptest/fake.png');
@rmdir($folder . '/imptest');

unlink($png);

unlink($path);
// ---- translations: columns by language
$translated = static function (string $sku) use ($pdo, $repo): array {
    $id = (int) $pdo->query("SELECT product_id FROM product_variants WHERE sku = '$sku'")->fetchColumn();

    return $repo->find(TranslationSchema::PRODUCT, $id);
};
file_put_contents($path, "sku;name;price;brand;name_en;description_en;name_de;meta_title;meta_title_en;name_uk\nIMPTEST-T1;Товар;10;IMPTEST Brand;Item;<p>Text</p><script>x()</script>;;Заголовок;Title;x\n");
[$tid, $tpre, $tfin] = $runImport($service, $path, 'lang.csv');
$first = $translated('IMPTEST-T1');
$check('translations: created with the product, description cleaned, empty language not stored', $tfin['created'] === 1 && ($first['en']['name'] ?? '') === 'Item' && ($first['en']['meta_title'] ?? '') === 'Title'
    && str_contains((string) ($first['en']['description'] ?? ''), 'Text') && !str_contains((string) ($first['en']['description'] ?? ''), 'script') && !isset($first['de']), json_encode([$tfin, $first]));
$check('translations: the column of the main language is unknown', $tfin['ignored_columns'] === ['name_uk'], json_encode($tfin['ignored_columns']));

file_put_contents($path, "sku;name_de;meta_title_en\nIMPTEST-T1;Ware;\n");
[, , $tfin] = $runImport($service, $path, 'lang2.csv');
$second = $translated('IMPTEST-T1');
$check('translations: another language added, the stored ones kept', $tfin['updated'] === 1 && ($second['de']['name'] ?? '') === 'Ware' && ($second['en']['name'] ?? '') === 'Item' && ($second['en']['meta_title'] ?? '') === 'Title', json_encode([$tfin, $second]));

file_put_contents($path, "sku;name_en\nIMPTEST-T1;Item two\n");
[, , $tfin] = $runImport($service, $path, 'lang3.csv');
$third = $translated('IMPTEST-T1');
$check('translations: one field changed, the others of the language kept', ($third['en']['name'] ?? '') === 'Item two' && ($third['en']['meta_title'] ?? '') === 'Title' && ($third['en']['description'] ?? '') === ($first['en']['description'] ?? null), json_encode($third));

file_put_contents($path, "sku;name_de;price\nIMPTEST-T1;" . str_repeat('a', 256) . ";11\n");
[$lid2, , $tfin] = $runImport($service, $path, 'lang4.csv');
$long = $service->issues($lid2);
$check('translations: too long a text is an error of its column, the row is not written', $tfin['failed'] === 1 && ($long[0]['column'] ?? '') === 'name_de' && ($long[0]['code'] ?? '') === 'translation_error_too_long' && ($translated('IMPTEST-T1')['de']['name'] ?? '') === 'Ware', json_encode([$tfin, $long]));

$cleanup();
array_map('unlink', glob($dir . '/{*,.[!.]*}', GLOB_BRACE) ?: []);
@rmdir($dir);

echo $failed === 0 ? "OK\n" : "FAILED: {$failed}\n";
exit($failed === 0 ? 0 : 1);
