<?php

declare(strict_types=1);

namespace App\Translation;

/**
 * What can be translated: for every kind of record the table of the original, the table of its translations, the
 * column that links them and the translatable fields with their kind ("line" = one line of text, "text" = several
 * lines of plain text, "html" = the safe HTML subset of a product description) and the longest allowed text.
 *
 * This list is the whitelist of every translation query: a table, column or field that is not here is never used in SQL.
 */
final class TranslationSchema
{
    public const PRODUCT = 'product';
    public const CATEGORY = 'category';
    public const BRAND = 'brand';
    public const ATTRIBUTE_GROUP = 'attribute_group';
    public const ATTRIBUTE = 'attribute';
    public const ATTRIBUTE_VALUE = 'attribute_value';
    public const DELIVERY_METHOD = 'delivery_method';
    public const PAYMENT_METHOD = 'payment_method';
    public const CONTENT_PAGE = 'content_page';

    /** A language code as used by the shop: "en", "uk", "pt-br". */
    public const LOCALE_PATTERN = '/^[a-z]{2,8}(?:-[a-z0-9]{2,8})?$/';

    private const ENTITIES = [
        self::PRODUCT => [
            'table' => 'products',
            'translations' => 'product_translations',
            'key' => 'product_id',
            'fields' => [
                'name' => ['line', 255],
                'description' => ['html', 20000],
                'meta_title' => ['line', 255],
                'meta_description' => ['line', 500],
            ],
        ],
        self::CATEGORY => [
            'table' => 'categories',
            'translations' => 'category_translations',
            'key' => 'category_id',
            'fields' => [
                'name' => ['line', 150],
                'description' => ['text', 5000],
                'meta_title' => ['line', 255],
                'meta_description' => ['line', 500],
            ],
        ],
        self::BRAND => [
            'table' => 'brands',
            'translations' => 'brand_translations',
            'key' => 'brand_id',
            'fields' => ['name' => ['line', 150]],
        ],
        self::ATTRIBUTE_GROUP => [
            'table' => 'attribute_groups',
            'translations' => 'attribute_group_translations',
            'key' => 'group_id',
            'fields' => ['name' => ['line', 150]],
        ],
        self::ATTRIBUTE => [
            'table' => 'attributes',
            'translations' => 'attribute_translations',
            'key' => 'attribute_id',
            'fields' => ['name' => ['line', 150], 'unit' => ['line', 32]],
        ],
        self::ATTRIBUTE_VALUE => [
            'table' => 'attribute_values',
            'translations' => 'attribute_value_translations',
            'key' => 'value_id',
            'fields' => ['label' => ['line', 150]],
        ],
        self::DELIVERY_METHOD => [
            'table' => 'delivery_methods',
            'translations' => 'delivery_method_translations',
            'key' => 'delivery_method_id',
            'fields' => ['name' => ['line', 150], 'description' => ['text', 500], 'pickup_address' => ['text', 500]],
        ],
        self::PAYMENT_METHOD => [
            'table' => 'payment_methods',
            'translations' => 'payment_method_translations',
            'key' => 'payment_method_id',
            'fields' => ['name' => ['line', 150], 'description' => ['text', 500]],
        ],
        self::CONTENT_PAGE => [
            'table' => 'content_pages',
            'translations' => 'content_page_translations',
            'key' => 'page_id',
            'fields' => ['title' => ['line', 150], 'group_name' => ['line', 100], 'content' => ['rich', 100000], 'meta_title' => ['line', 255], 'meta_description' => ['text', 500]],
        ],
    ];

    /** @return string[] names of the kinds of records that can be translated */
    public static function entities(): array
    {
        return array_keys(self::ENTITIES);
    }

    public static function has(string $entity): bool
    {
        return isset(self::ENTITIES[$entity]);
    }

    /** @return array{table: string, translations: string, key: string, fields: array<string, array{0: string, 1: int}>} */
    public static function definition(string $entity): array
    {
        if (!isset(self::ENTITIES[$entity])) {
            throw new \InvalidArgumentException('Unknown translatable entity: ' . substr($entity, 0, 40));
        }

        return self::ENTITIES[$entity];
    }

    /** @return string[] */
    public static function fields(string $entity): array
    {
        return array_keys(self::definition($entity)['fields']);
    }

    public static function kind(string $entity, string $field): string
    {
        return self::definition($entity)['fields'][$field][0] ?? throw new \InvalidArgumentException('Unknown translatable field: ' . substr($field, 0, 40));
    }

    public static function limit(string $entity, string $field): int
    {
        return self::definition($entity)['fields'][$field][1] ?? throw new \InvalidArgumentException('Unknown translatable field: ' . substr($field, 0, 40));
    }

    public static function isLocale(string $locale): bool
    {
        return strlen($locale) <= 16 && preg_match(self::LOCALE_PATTERN, $locale) === 1;
    }
}
