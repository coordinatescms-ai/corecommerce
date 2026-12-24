<?php

declare(strict_types=1);

/**
 * Translations of brands, attribute groups, attributes and attribute values (the "translations" part of the admin forms), on
 * the database of .env. It makes its own rows (names TRD ...) and removes them; run it on a development or test database.
 *   php tests/Translation/dictionary_translations.php
 */

$tree = dirname(__DIR__, 2);
require_once $tree . '/config.php';

use App\Models\Attribute;
use App\Models\AttributeGroup;
use App\Models\Brand;
use App\Services\AttributeGroupService;
use App\Services\AttributeService;
use App\Services\BrandService;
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
$groups = new AttributeGroupService($form);
$brands = new BrandService($form);
$attributes = new AttributeService($form, $groups);
$count = static fn (string $table, string $column, int $id): int => (int) $pdo->query('SELECT COUNT(*) FROM ' . Connection::getQuotedTableName($table) . " WHERE {$column} = {$id}")->fetchColumn();

$cleanup = static function () use ($pdo): void {
    $pdo->exec('DELETE FROM ' . Connection::getQuotedTableName('attributes') . " WHERE name LIKE 'TRD%'");
    $pdo->exec('DELETE FROM ' . Connection::getQuotedTableName('attribute_groups') . " WHERE name LIKE 'TRD%'");
    $pdo->exec('DELETE FROM ' . Connection::getQuotedTableName('brands') . " WHERE name LIKE 'TRD%'");
};
$cleanup();

try {
    // ---- brands
    $r = $brands->save(['name' => 'TRD Бренд', 'translations' => ['en' => ['name' => 'TRD Brand'], 'de' => ['name' => ''], 'fr' => ['name' => 'x']]]);
    $brandId = (int) (Brand::where('name', '=', 'TRD Бренд')->first()->id ?? 0);
    $stored = $form->stored(TranslationSchema::BRAND, $brandId);
    $check('brand: created with a translation, empty and not offered languages skipped', $r['error'] === null && array_keys($stored) === ['en'] && $stored['en']['name'] === 'TRD Brand', json_encode([$r, $stored]));

    $r = $brands->save(['name' => 'TRD Бренд'], Brand::find($brandId));
    $check('brand: form without translations keeps them', $r['error'] === null && isset($form->stored(TranslationSchema::BRAND, $brandId)['en']));

    $r = $brands->save(['name' => 'TRD Бренд', 'translations' => ['en' => ['name' => str_repeat('я', 151)]]], Brand::find($brandId));
    $check('brand: too long translation refused, texts come back', $r['error'] === 'form_has_errors' && ($r['translation_errors']['en.name']['code'] ?? '') === 'translation_error_too_long' && isset($r['values']['translations']['en']['name']), json_encode($r['translation_errors']));
    $check('brand: refused save changed nothing', $form->stored(TranslationSchema::BRAND, $brandId)['en']['name'] === 'TRD Brand');

    $r = $brands->save(['name' => 'TRD Бренд', 'translations' => ['en' => ['name' => '']]], Brand::find($brandId));
    $check('brand: clearing the field removes the translation', $r['error'] === null && $form->stored(TranslationSchema::BRAND, $brandId) === []);

    $brands->save(['name' => 'TRD Бренд', 'translations' => ['de' => ['name' => 'TRD Marke']]], Brand::find($brandId));
    $brands->delete(Brand::find($brandId));
    $check('brand: deleting removes translations', Brand::find($brandId) === null && $count('brand_translations', 'brand_id', $brandId) === 0);

    $r = $brands->save(['name' => 'TRD Плоский']);
    $check('brand: import-style save without translations works', $r['error'] === null);

    // ---- attribute groups
    $r = $groups->save(['name' => 'TRD Група', 'sort_order' => '3', 'translations' => ['en' => ['name' => 'TRD Group'], 'de' => ['name' => 'TRD Gruppe']]]);
    $groupId = (int) (AttributeGroup::where('name', '=', 'TRD Група')->first()->id ?? 0);
    $stored = $form->stored(TranslationSchema::ATTRIBUTE_GROUP, $groupId);
    ksort($stored);
    $check('group: created with translations', $r['error'] === null && array_keys($stored) === ['de', 'en'] && $stored['de']['name'] === 'TRD Gruppe', json_encode([$r, $stored]));

    $r = $groups->save(['name' => 'TRD Група', 'sort_order' => '3', 'translations' => ['de' => ['name' => str_repeat('я', 151)]]], AttributeGroup::find($groupId));
    $check('group: too long refused', $r['error'] === 'form_has_errors' && isset($r['translation_errors']['de.name']), json_encode($r));

    $groups->delete(AttributeGroup::find($groupId));
    $check('group: deleting removes translations', $count('attribute_group_translations', 'group_id', $groupId) === 0);

    // ---- attributes and their values
    $post = ['name' => 'TRD Колір', 'code' => 'trd_color', 'type' => 'select', 'group_id' => '', 'sort_order' => '0', 'is_filterable' => '1', 'new_values' => "Червоний\nСиній",
        'translations' => ['en' => ['name' => 'TRD Colour', 'unit' => ''], 'de' => ['name' => 'TRD Farbe']]];
    $r = $attributes->save($post);
    $attribute = $r['attribute'];
    $check('attribute: created', $attribute !== null && $r['errors'] === [], json_encode($r['errors']));
    $attributeId = (int) ($attribute->id ?? 0);
    $stored = $form->stored(TranslationSchema::ATTRIBUTE, $attributeId);
    ksort($stored);
    $check('attribute: name translations stored', array_keys($stored) === ['de', 'en'] && $stored['en']['name'] === 'TRD Colour' && ($stored['en']['unit'] ?? null) === null, json_encode($stored));

    $rows = $attributes->valueRows($attributeId);
    $check('attribute: two values were created', count($rows) === 2);
    $first = (int) $rows[0]['id'];
    $second = (int) $rows[1]['id'];

    $edit = static function (array $extra) use ($rows): array {
        $values = [];

        foreach ($rows as $row) {
            $values[$row['id']] = ['label' => $row['label'], 'swatch' => $row['swatch'], 'sort_order' => (string) $row['sort_order']];
        }

        return ['name' => 'TRD Колір', 'type' => 'select', 'group_id' => '', 'sort_order' => '0', 'is_filterable' => '1', 'values' => $values] + $extra;
    };

    $r = $attributes->save($edit(['value_translations' => [(string) $first => ['en' => 'Red', 'de' => 'Rot'], (string) $second => ['en' => 'Blue']]]), Attribute::find($attributeId));
    $valueStored = $form->storedMany(TranslationSchema::ATTRIBUTE_VALUE, [$first, $second]);
    $check('values: translations stored per value', $r['attribute'] !== null && ($valueStored[$first]['de']['label'] ?? '') === 'Rot' && ($valueStored[$second]['en']['label'] ?? '') === 'Blue' && !isset($valueStored[$second]['de']), json_encode([$r['errors'], $valueStored]));

    $r = $attributes->save($edit([]), Attribute::find($attributeId));
    $check('values: form without value_translations keeps them', $r['attribute'] !== null && count($form->storedMany(TranslationSchema::ATTRIBUTE_VALUE, [$first, $second])) === 2);

    $r = $attributes->save($edit(['value_translations' => [(string) $first => ['en' => str_repeat('я', 151)]]]), Attribute::find($attributeId));
    $check('values: too long label refused with the error key', $r['attribute'] === null && isset($r['errors']['value_translations']["{$first}.en.label"]), json_encode($r['errors']));
    $check('values: refused save changed nothing', ($form->storedMany(TranslationSchema::ATTRIBUTE_VALUE, [$first])[$first]['de']['label'] ?? '') === 'Rot');

    $r = $attributes->save($edit(['value_translations' => [(string) $first => ['en' => '', 'de' => '']]]), Attribute::find($attributeId));
    $check('values: clearing removes them', ($form->storedMany(TranslationSchema::ATTRIBUTE_VALUE, [$first])[$first] ?? []) === []);

    $r = $attributes->save($edit(['value_translations' => [(string) $second => ['de' => 'Blau']]]), Attribute::find($attributeId));
    $check('values: other value kept', ($form->storedMany(TranslationSchema::ATTRIBUTE_VALUE, [$second])[$second]['en']['label'] ?? '') === 'Blue' && ($form->storedMany(TranslationSchema::ATTRIBUTE_VALUE, [$second])[$second]['de']['label'] ?? '') === 'Blau');

    // deleting a value together with its translations
    $withDelete = $edit(['value_translations' => [(string) $second => ['en' => 'Blue']]]);
    $withDelete['values'][$second]['delete'] = '1';
    $r = $attributes->save($withDelete, Attribute::find($attributeId));
    $check('values: deleted value takes its translations along', $r['attribute'] !== null && $count('attribute_value_translations', 'value_id', $second) === 0, json_encode($r['errors']));

    $attributes->delete(Attribute::find($attributeId));
    $check('attribute: deleting removes name translations', $count('attribute_translations', 'attribute_id', $attributeId) === 0);
} finally {
    $cleanup();
}

echo $failed === 0 ? "\nAll checks passed.\n" : "\n{$failed} check(s) FAILED.\n";
exit($failed === 0 ? 0 : 1);
