<?php

declare(strict_types=1);

/**
 * Translations in the category admin (CategoryService::save with the "translations" part of the form), on the database of
 * .env. It makes its own categories (names TRCAT ...) and removes them; run it on a development or test database.
 *   php tests/Translation/category_translations.php
 */

$tree = dirname(__DIR__, 2);
require_once $tree . '/config.php';

use App\Models\Category;
use App\Services\CategoryService;
use App\Services\ImageUploader;
use App\Support\LocalePolicy;
use App\Translation\TranslationForm;
use App\Translation\TranslationInput;
use App\Translation\TranslationRepository;
use App\Translation\TranslationSchema;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\I18n\LocaleManager;

Connection::configure($config['database']);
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
$service = new CategoryService(new ImageUploader(sys_get_temp_dir()), $form);

$table = Connection::getQuotedTableName('categories');
$cleanup = static function () use ($pdo, $table): void {
    $pdo->exec("DELETE FROM {$table} WHERE name LIKE 'TRCAT%'");
};
$cleanup();

try {
    $check('form offers the other languages with labels', array_column($form->languages(), 'code') === ['en', 'de'] && $form->languages()[0]['label'] !== '');

    // ---- create with translations
    $post = ['name' => 'TRCAT Навушники', 'slug' => 'trcat-headphones', 'translations' => [
        'en' => ['name' => 'TRCAT Headphones', 'description' => "Audio\r\n\r\n\r\n\r\ndevices", 'meta_title' => 'Buy headphones', 'meta_description' => ''],
        'de' => ['name' => 'TRCAT Kopfhörer'],
        'uk' => ['name' => 'main language is ignored'],
        'fr' => ['name' => 'not offered'],
    ]];
    $result = $service->save($post, null);
    $category = $result['category'];
    $check('create: saved', $category !== null && $result['errors'] === [], json_encode($result['errors']));
    $id = (int) ($category->id ?? 0);
    $stored = $form->stored(TranslationSchema::CATEGORY, $id);
    ksort($stored);
    $check('create: translations stored, tidied, only offered languages', array_keys($stored) === ['de', 'en'] && $stored['en']['description'] === "Audio\n\ndevices" && $stored['en']['meta_description'] === null && $stored['de']['name'] === 'TRCAT Kopfhörer', json_encode($stored));
    $check('create: main language columns untouched by translations', Category::find($id)->name === 'TRCAT Навушники');

    // ---- the form without translations keeps them (e.g. an old form, or a language switched off)
    $result = $service->save(['name' => 'TRCAT Навушники 2', 'slug' => 'trcat-headphones'], null, Category::find($id));
    $check('update without the translations part keeps them', $result['category'] !== null && count($form->stored(TranslationSchema::CATEGORY, $id)) === 2);

    // ---- update: change one language, clear another
    $result = $service->save(['name' => 'TRCAT Навушники 2', 'slug' => 'trcat-headphones', 'translations' => [
        'en' => ['name' => 'TRCAT Headphones 2', 'description' => '', 'meta_title' => '', 'meta_description' => ''],
        'de' => ['name' => '', 'description' => '', 'meta_title' => '', 'meta_description' => ''],
    ]], null, Category::find($id));
    $stored = $form->stored(TranslationSchema::CATEGORY, $id);
    $check('update: changed and cleared', $result['category'] !== null && array_keys($stored) === ['en'] && $stored['en']['name'] === 'TRCAT Headphones 2' && $stored['en']['description'] === null, json_encode($stored));

    // ---- too long translation: nothing is saved, the form gets the texts back
    $before = (string) Category::find($id)->name;
    $result = $service->save(['name' => 'TRCAT Changed', 'slug' => 'trcat-headphones', 'translations' => ['en' => ['name' => str_repeat('я', 151)]]], null, Category::find($id));
    $check('too long: refused with an error for the language and field', $result['category'] === null && ($result['errors']['translations']['en.name']['code'] ?? '') === 'translation_error_too_long', json_encode($result['errors']));
    $check('too long: texts come back to the form', isset($result['values']['translations']['en']['name']));
    $check('too long: nothing changed in the database', (string) Category::find($id)->name === $before && $form->stored(TranslationSchema::CATEGORY, $id)['en']['name'] === 'TRCAT Headphones 2');

    // ---- an error in the main part: translations are not saved either
    $result = $service->save(['name' => '', 'slug' => 'trcat-x', 'translations' => ['de' => ['name' => 'TRCAT Should not be saved']]], null, Category::find($id));
    $check('main error: translations not saved', $result['category'] === null && !isset($form->stored(TranslationSchema::CATEGORY, $id)['de']));

    // ---- a language that is switched off keeps its texts
    $repo->save(TranslationSchema::CATEGORY, $id, ['fr' => ['name' => 'TRCAT Casques']]);
    $service->save(['name' => 'TRCAT Навушники 2', 'slug' => 'trcat-headphones', 'translations' => ['en' => ['name' => 'TRCAT Headphones 3']]], null, Category::find($id));
    $check('a language that is not offered keeps its texts', ($repo->find(TranslationSchema::CATEGORY, $id)['fr']['name'] ?? '') === 'TRCAT Casques');

    // ---- deleting the category deletes its translations
    $error = $service->delete(Category::find($id));
    $translationTable = Connection::getQuotedTableName('category_translations');
    $check('delete: category and translations are gone', $error === null && Category::find($id) === null && (int) $pdo->query("SELECT COUNT(*) FROM {$translationTable} WHERE category_id = {$id}")->fetchColumn() === 0, (string) $error);
} finally {
    $cleanup();
}

echo $failed === 0 ? "\nAll checks passed.\n" : "\n{$failed} check(s) FAILED.\n";
exit($failed === 0 ? 0 : 1);
