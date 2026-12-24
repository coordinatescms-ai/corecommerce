<?php

declare(strict_types=1);

/**
 * Translations in the product admin (ProductService::save with the "translations" part of the form), on the database of
 * .env. It makes its own product and brand (names TRP ...) and removes them; run it on a development or test database.
 *   php tests/Translation/product_translations.php
 */

$app = require dirname(__DIR__, 2) . '/bootstrap/cron.php';

use App\Models\Brand;
use App\Models\Product;
use App\Services\BrandService;
use App\Services\ProductService;
use App\Support\LocalePolicy;
use App\Translation\TranslationForm;
use App\Translation\TranslationInput;
use App\Translation\TranslationRepository;
use App\Translation\TranslationSchema;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\I18n\LocaleManager;

$pdo = Connection::getInstance();

$failed = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . ($ok || $detail === '' ? '' : '  (' . $detail . ')') . "\n";
    $failed += $ok ? 0 : 1;
};

// A shop whose main language is Ukrainian and which offers Ukrainian, English and German.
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

$service = $app->make(ProductService::class);
$brands = $app->make(BrandService::class);

$cleanup = static function () use ($pdo): void {
    $pdo->exec('DELETE FROM ' . Connection::getQuotedTableName('products') . " WHERE name LIKE 'TRP%'");
    $pdo->exec('DELETE FROM ' . Connection::getQuotedTableName('brands') . " WHERE name LIKE 'TRP%'");
};
$cleanup();

try {
    $brands->save(['name' => 'TRP Brand']);
    $brandId = (int) Brand::where('name', '=', 'TRP Brand')->first()->id;
    $base = ['name' => 'TRP Навушники', 'slug' => 'trp-headphones', 'brand_id' => (string) $brandId, 'price' => '10.00', 'stock' => '5', 'sku' => 'TRP-1'];

    $check('empty form has a translations part', $service->emptyValues()['translations'] === []);

    // ---- create with translations
    $result = $service->save($base + ['translations' => [
        'en' => ['name' => 'TRP Headphones', 'description' => '<p>Great <b>sound</b></p><script>x()</script>', 'meta_title' => 'Buy', 'meta_description' => ''],
        'de' => ['name' => 'TRP Kopfhörer', 'description' => '<p><br></p>'],
        'uk' => ['name' => 'main language is ignored'],
        'fr' => ['name' => 'not offered'],
    ]]);
    $product = $result['product'];
    $check('create: saved', $product !== null && $result['errors'] === [], json_encode($result['errors']));
    $id = (int) ($product->id ?? 0);
    $stored = $form->stored(TranslationSchema::PRODUCT, $id);
    ksort($stored);
    $check('create: stored for the offered languages only', array_keys($stored) === ['de', 'en'], json_encode($stored));
    $check('create: html cleaned, empty html is no text', ($stored['en']['description'] ?? '') === '<p>Great <b>sound</b></p>' && array_key_exists('description', $stored['de']) && $stored['de']['description'] === null && $stored['en']['meta_description'] === null, json_encode($stored));
    $check('create: main language columns untouched', Product::find($id)->name === 'TRP Навушники' && Product::find($id)->description === null);

    // ---- a form without the translations part keeps them (CSV import, an old form)
    $result = $service->save($base + ['price' => '11.00'], Product::find($id));
    $check('update without the translations part keeps them', $result['product'] !== null && count($form->stored(TranslationSchema::PRODUCT, $id)) === 2, json_encode($result['errors']));

    // ---- update: change one language, clear another
    $result = $service->save($base + ['translations' => [
        'en' => ['name' => 'TRP Headphones 2', 'description' => '', 'meta_title' => '', 'meta_description' => ''],
        'de' => ['name' => '', 'description' => '', 'meta_title' => '', 'meta_description' => ''],
    ]], Product::find($id));
    $stored = $form->stored(TranslationSchema::PRODUCT, $id);
    $check('update: changed and cleared', $result['product'] !== null && array_keys($stored) === ['en'] && $stored['en']['name'] === 'TRP Headphones 2' && $stored['en']['description'] === null, json_encode([$result['errors'], $stored]));

    // ---- too long: nothing is saved, the form gets the texts back
    $result = $service->save(['name' => 'TRP Changed'] + $base + ['translations' => ['en' => ['name' => str_repeat('я', 256), 'meta_description' => str_repeat('я', 501)]]], Product::find($id));
    $check('too long: refused with errors per language and field', $result['product'] === null && ($result['errors']['translations']['en.name']['code'] ?? '') === 'translation_error_too_long' && isset($result['errors']['translations']['en.meta_description']), json_encode($result['errors']));
    $check('too long: texts come back to the form', isset($result['values']['translations']['en']['name']));
    $check('too long: nothing changed', Product::find($id)->name === 'TRP Навушники' && $form->stored(TranslationSchema::PRODUCT, $id)['en']['name'] === 'TRP Headphones 2');

    // ---- an error in the main part: translations are not saved either
    $result = $service->save(['name' => ''] + $base + ['translations' => ['de' => ['name' => 'TRP Should not be saved']]], Product::find($id));
    $check('main error: translations not saved', $result['product'] === null && !isset($form->stored(TranslationSchema::PRODUCT, $id)['de']));

    // ---- a validation-only run (import preview) writes nothing
    $service->save($base + ['translations' => ['de' => ['name' => 'TRP Preview']]], Product::find($id), ['validate_only' => true]);
    $check('validate only: nothing written', !isset($form->stored(TranslationSchema::PRODUCT, $id)['de']));

    // ---- a language that is switched off keeps its texts
    $repo->save(TranslationSchema::PRODUCT, $id, ['fr' => ['name' => 'TRP Casques']]);
    $service->save($base + ['translations' => ['en' => ['name' => 'TRP Headphones 3']]], Product::find($id));
    $check('a language that is not offered keeps its texts', ($repo->find(TranslationSchema::PRODUCT, $id)['fr']['name'] ?? '') === 'TRP Casques');

    // ---- deleting the product deletes its translations
    $pdo->exec('DELETE FROM ' . Connection::getQuotedTableName('products') . ' WHERE id = ' . $id);
    $left = (int) $pdo->query('SELECT COUNT(*) FROM ' . Connection::getQuotedTableName('product_translations') . ' WHERE product_id = ' . $id)->fetchColumn();
    $check('delete: translations are gone', $left === 0);
} finally {
    $cleanup();
}

echo $failed === 0 ? "\nAll checks passed.\n" : "\n{$failed} check(s) FAILED.\n";
exit($failed === 0 ? 0 : 1);
