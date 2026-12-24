<?php

declare(strict_types=1);

namespace App\Services;

use App\Attributes\AttributeType;
use App\Models\Attribute;
use App\Models\AttributeGroup;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Support\Slugger;
use App\Translation\TranslationForm;
use App\Translation\TranslationSchema;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\TransactionManager;

/**
 * The global attribute dictionary: one list of attributes (with a system type) and their values.
 * Errors are translation keys indexed by field ('_form' for general ones, 'values' for the value list).
 */
class AttributeService
{
    public const NAME_MIN = 2;
    public const NAME_MAX = 150;
    public const CODE_MAX = 64;
    public const UNIT_MAX = 32;
    public const SCALE_MAX = 6;
    public const LABEL_MAX = 150;
    public const SORT_LIMIT = 100000;
    public const NEW_VALUES_MAX = 200;
    /** Value of the group list that means "create the group typed in the field next to it". */
    public const NEW_GROUP = '__new';

    public function __construct(private TranslationForm $translations, private AttributeGroupService $groups)
    {
    }

    /**
     * Rows of the list, grouped order: group (by its order, no group last), then the attribute order.
     *
     * @return array<int, array{attribute: Attribute, group: ?string, values: int, products: int}>
     */
    public function rows(): array
    {
        $attributes = Connection::getQuotedTableName('attributes');
        $groups = Connection::getQuotedTableName('attribute_groups');
        $values = Connection::getQuotedTableName('attribute_values');
        $bindings = Connection::getQuotedTableName('product_attributes');

        $sql = "SELECT a.*, g.name AS group_name,
                    (SELECT COUNT(*) FROM {$values} v WHERE v.attribute_id = a.id) AS values_count,
                    (SELECT COUNT(*) FROM {$bindings} b WHERE b.attribute_id = a.id) AS products_count
                FROM {$attributes} a
                LEFT JOIN {$groups} g ON g.id = a.group_id
                ORDER BY (g.id IS NULL), g.sort_order, g.name, a.sort_order, a.name";

        $rows = [];

        foreach (Connection::getInstance()->query($sql)->fetchAll(\PDO::FETCH_ASSOC) as $data) {
            $extra = [
                'group' => $data['group_name'],
                'values' => (int) $data['values_count'],
                'products' => (int) $data['products_count'],
            ];
            unset($data['group_name'], $data['values_count'], $data['products_count']);
            $rows[] = ['attribute' => Attribute::hydrate($data)] + $extra;
        }

        return $rows;
    }

    public function typeOf(Attribute $attribute): AttributeType
    {
        return AttributeType::tryFrom((string) $attribute->type) ?? AttributeType::Select;
    }

    public function isUsed(int $attributeId): bool
    {
        $table = Connection::getQuotedTableName('product_attributes');
        $stmt = Connection::getInstance()->prepare("SELECT 1 FROM {$table} WHERE attribute_id = ? LIMIT 1");
        $stmt->execute([$attributeId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Value rows of the form for an existing attribute (with the number of uses of each value).
     *
     * @return array<int, array{id: int, code: string, label: string, swatch: string, sort_order: int, delete: bool, used: int}>
     */
    public function valueRows(int $attributeId): array
    {
        $values = AttributeValue::where('attribute_id', '=', $attributeId)->orderBy('sort_order')->orderBy('label')->get();
        $used = $this->valueUsage($attributeId);
        $rows = [];

        foreach ($values as $value) {
            $rows[] = [
                'id' => (int) $value->id,
                'code' => (string) $value->code,
                'label' => (string) $value->label,
                'swatch' => (string) ($value->swatch ?? ''),
                'sort_order' => (int) $value->sort_order,
                'delete' => false,
                'used' => $used[(int) $value->id] ?? 0,
            ];
        }

        return $rows;
    }

    /**
     * @return int[] ids of the categories the attribute is offered for
     */
    public function categoryIds(int $attributeId): array
    {
        $table = Connection::getQuotedTableName('category_attributes');
        $stmt = Connection::getInstance()->prepare("SELECT category_id FROM {$table} WHERE attribute_id = ?");
        $stmt->execute([$attributeId]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * @return array<int, array{value: int, label: string}> groups for the select ("no group" first is added by the caller)
     */
    public function groupOptions(): array
    {
        $groups = AttributeGroup::all();
        usort($groups, fn ($a, $b) => ((int) $a->sort_order <=> (int) $b->sort_order) ?: strnatcasecmp((string) $a->name, (string) $b->name));

        return array_map(fn ($g) => ['value' => (int) $g->id, 'label' => (string) $g->name], $groups);
    }

    /**
     * Validates the form and saves the attribute with its values and category links.
     *
     * @param array $input raw $_POST
     * @return array{attribute: ?Attribute, errors: array<string,mixed>, values: array<string,mixed>}
     *   errors: translation keys by field; 'translations' and 'value_translations' hold arrays of "<language>.<field>" => {code, params}
     */
    public function save(array $input, ?Attribute $existing = null): array
    {
        $errors = [];
        $values = $this->normalize($input, $existing);
        $existingId = $existing !== null ? (int) $existing->id : null;

        $this->validateName($values['name'], $existingId, $errors);

        if ($existing === null) {
            $this->validateCode($values, $errors);
        }

        $type = AttributeType::tryFrom($values['type']);

        if ($type === null) {
            $errors['type'] = 'error_attribute_type_invalid';
        } elseif ($existing !== null && $type !== $this->typeOf($existing) && $this->isUsed($existingId)) {
            $errors['type'] = 'error_attribute_type_locked';
        }

        if ($type === AttributeType::Number) {
            $this->validateNumberConfig($values, $errors);
        } else {
            $values['unit'] = '';
            $values['number_scale'] = '0';
        }

        $this->validateGroup($values, $errors);
        $this->validateSort($values['sort_order'], 'sort_order', $errors);
        $this->validateCategories($values, $errors);

        $stored = $existingId !== null ? $this->valueRows($existingId) : [];

        if ($type !== null && $type->hasValues()) {
            $this->validateValues($values, $stored, $errors);
        } else {
            $values['value_rows'] = [];
            $values['new_values'] = '';
        }

        $translated = $this->translations->clean(TranslationSchema::ATTRIBUTE, $input['translations'] ?? null);
        $valueTranslated = $type !== null && $type->hasValues() ? $this->cleanValueTranslations($input, $stored) : ['rows' => [], 'errors' => []];
        $values['translations'] = $translated['rows'];
        $values['value_translations'] = $valueTranslated['rows'];

        if ($translated['errors'] !== []) {
            $errors['translations'] = $translated['errors'];
        }

        if ($valueTranslated['errors'] !== []) {
            $errors['value_translations'] = $valueTranslated['errors'];
        }

        if ($type === null || $errors !== []) {
            return ['attribute' => null, 'errors' => $errors, 'values' => $values];
        }

        try {
            $attribute = TransactionManager::transaction(function () use ($existing, $values, $type, $stored, $translated, $valueTranslated) {
                $attribute = $existing ?? new Attribute();

                if ($existing === null) {
                    $attribute->code = $values['code'];
                }

                $attribute->name = $values['name'];
                $attribute->type = $type->value;
                $attribute->unit = $values['unit'] !== '' ? $values['unit'] : null;
                $attribute->number_scale = (int) $values['number_scale'];
                $attribute->group_id = $values['group_raw'] === self::NEW_GROUP
                    ? (int) $this->groups->findOrCreate($values['new_group'])->id
                    : $values['group_id'];
                $attribute->is_filterable = $values['is_filterable'] ? 1 : 0;
                $attribute->sort_order = (int) $values['sort_order'];
                $attribute->save();

                $this->saveValues($attribute, $type, $values, $stored);
                $this->saveCategories((int) $attribute->id, $values['category_ids']);
                $this->saveTranslations((int) $attribute->id, $values, $translated['rows'], $valueTranslated['rows']);

                return $attribute;
            });
        } catch (\RuntimeException $e) {
            $key = $this->duplicateKey($e);

            if ($key === null) {
                throw $e;
            }

            return ['attribute' => null, 'errors' => [$key[0] => $key[1]], 'values' => $values];
        }

        return ['attribute' => $attribute, 'errors' => [], 'values' => $values];
    }

    /**
     * @return ?string translation key of the reason why the attribute cannot be deleted, null when it was deleted
     */
    public function delete(Attribute $attribute): ?string
    {
        if ($this->isUsed((int) $attribute->id)) {
            return 'error_attribute_in_use';
        }

        try {
            $attribute->delete();
        } catch (\RuntimeException) {
            return 'error_attribute_in_use';
        }

        return null;
    }

    /** @return array<int,int> value id => uses (products and variants) */
    private function valueUsage(int $attributeId): array
    {
        $choices = Connection::getQuotedTableName('product_attribute_choices');
        $options = Connection::getQuotedTableName('variant_option_values');
        $offered = Connection::getQuotedTableName('product_option_values');
        $stmt = Connection::getInstance()->prepare(
            "SELECT value_id, COUNT(*) FROM (
                SELECT value_id FROM {$choices} WHERE attribute_id = ?
                UNION ALL
                SELECT value_id FROM {$options} WHERE attribute_id = ?
                UNION ALL
                SELECT value_id FROM {$offered} WHERE attribute_id = ?
             ) u GROUP BY value_id"
        );
        $stmt->execute([$attributeId, $attributeId, $attributeId]);
        $used = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$valueId, $count]) {
            $used[(int) $valueId] = (int) $count;
        }

        return $used;
    }

    private function saveValues(Attribute $attribute, AttributeType $type, array $values, array $stored): void
    {
        $attributeId = (int) $attribute->id;

        if (!$type->hasValues()) {
            // A type without dictionary values: the old values (never used, the type is locked otherwise) go away.
            AttributeValue::where('attribute_id', '=', $attributeId)->delete();

            return;
        }

        $models = [];

        foreach (AttributeValue::where('attribute_id', '=', $attributeId)->get() as $model) {
            $models[(int) $model->id] = $model;
        }

        $codes = [];
        $maxSort = 0;

        foreach ($models as $model) {
            $codes[mb_strtolower((string) $model->code)] = true;
            $maxSort = max($maxSort, (int) $model->sort_order);
        }

        foreach ($values['value_rows'] as $row) {
            $model = $models[$row['id']] ?? null;

            if ($model === null) {
                continue;
            }

            if ($row['delete']) {
                $model->delete();
                continue;
            }

            $swatch = $row['swatch'] !== '' ? $row['swatch'] : null;

            if ((string) $model->label !== $row['label'] || $model->swatch !== $swatch || (int) $model->sort_order !== $row['sort_order']) {
                $model->label = $row['label'];
                $model->swatch = $swatch;
                $model->sort_order = $row['sort_order'];
                $model->save();
            }
        }

        foreach ($values['new_value_labels'] as $label) {
            $maxSort += 10;
            $base = Slugger::slug($label, self::CODE_MAX);
            $base = $base !== '' ? $base : 'value';
            $code = $base;

            for ($i = 2; isset($codes[$code]); $i++) {
                $suffix = '-' . $i;
                $code = substr($base, 0, self::CODE_MAX - strlen($suffix)) . $suffix;
            }

            $codes[$code] = true;

            AttributeValue::create([
                'attribute_id' => $attributeId,
                'code' => $code,
                'label' => $label,
                'sort_order' => $maxSort,
            ]);
        }
    }

    /** @param int[] $categoryIds */
    private function saveCategories(int $attributeId, array $categoryIds): void
    {
        $table = Connection::getQuotedTableName('category_attributes');
        $pdo = Connection::getInstance();

        $pdo->prepare("DELETE FROM {$table} WHERE attribute_id = ?")->execute([$attributeId]);

        $insert = $pdo->prepare("INSERT INTO {$table} (category_id, attribute_id, sort_order) VALUES (?, ?, 0)");

        foreach ($categoryIds as $categoryId) {
            $insert->execute([$categoryId, $attributeId]);
        }
    }

    /**
     * Only known fields, only strings, trimmed and with normalised whitespace.
     */
    private function normalize(array $input, ?Attribute $existing): array
    {
        $valid = fn (string $v): string => mb_check_encoding($v, 'UTF-8') ? $v : '';
        $text = fn (string $key): string => is_string($input[$key] ?? null) ? $valid($input[$key]) : '';
        $line = fn (string $v): string => trim(preg_replace('/\s+/u', ' ', $v) ?? $v);

        $groupRaw = trim($text('group_id'));
        $categoryIds = [];
        $categoryInvalid = false;

        foreach (is_array($input['category_ids'] ?? null) ? $input['category_ids'] : [] as $raw) {
            if (is_string($raw) && ctype_digit($raw) && strlen($raw) <= 18 && (int) $raw > 0) {
                $categoryIds[(int) $raw] = (int) $raw;
            } else {
                $categoryInvalid = true;
            }
        }

        $rows = [];

        foreach (is_array($input['values'] ?? null) ? $input['values'] : [] as $id => $row) {
            if (!is_array($row) || !is_scalar($id) || !ctype_digit((string) $id)) {
                continue;
            }

            $get = fn (string $k): string => is_string($row[$k] ?? null) ? $valid($row[$k]) : '';
            $rows[] = [
                'id' => (int) $id,
                'label' => $line($get('label')),
                'swatch' => strtolower(trim($get('swatch'))),
                'sort_raw' => trim($get('sort_order')),
                'delete' => $get('delete') === '1',
            ];
        }

        return [
            'name' => $line($text('name')),
            'code' => $existing !== null ? (string) $existing->code : strtolower($line($text('code'))),
            'type' => trim($text('type')),
            'unit' => $line($text('unit')),
            'number_scale' => trim($text('number_scale')) === '' ? '0' : trim($text('number_scale')),
            'group_raw' => $groupRaw,
            'new_group' => $line($text('new_group')),
            'group_id' => ctype_digit($groupRaw) && $groupRaw !== '' && strlen($groupRaw) <= 18 ? (int) $groupRaw : null,
            'is_filterable' => ($input['is_filterable'] ?? '') === '1',
            'sort_order' => trim($text('sort_order')),
            'category_ids' => array_values($categoryIds),
            'category_invalid' => $categoryInvalid,
            'posted_rows' => $rows,
            'new_values' => str_replace(["\r\n", "\r"], "\n", $text('new_values')),
            'value_rows' => [],
            'new_value_labels' => [],
        ];
    }

    private function validateName(string $name, ?int $ignoreId, array &$errors): void
    {
        if ($name === '') {
            $errors['name'] = 'error_attribute_name_required';
        } elseif (preg_match('/[\p{C}]/u', $name)) {
            $errors['name'] = 'error_attribute_name_invalid';
        } elseif (mb_strlen($name) < self::NAME_MIN) {
            $errors['name'] = 'error_attribute_name_short';
        } elseif (mb_strlen($name) > self::NAME_MAX) {
            $errors['name'] = 'error_attribute_name_long';
        } else {
            $query = Attribute::where('name', '=', $name);

            if ($ignoreId !== null) {
                $query->where('id', '<>', $ignoreId);
            }

            if ($query->count() > 0) {
                $errors['name'] = 'error_attribute_name_taken';
            }
        }
    }

    private function validateCode(array &$values, array &$errors): void
    {
        if ($values['code'] === '') {
            if (isset($errors['name'])) {
                return;
            }

            $base = Slugger::slug($values['name'], self::CODE_MAX);
            $base = $base !== '' ? $base : 'attribute';
            $code = $base;

            for ($i = 2; Attribute::where('code', '=', $code)->count() > 0; $i++) {
                $suffix = '-' . $i;
                $code = substr($base, 0, self::CODE_MAX - strlen($suffix)) . $suffix;
            }

            $values['code'] = $code;

            return;
        }

        if (strlen($values['code']) > self::CODE_MAX) {
            $errors['code'] = 'error_attribute_code_long';
        } elseif (!preg_match('/^[a-z0-9]+(?:[-_][a-z0-9]+)*$/', $values['code'])) {
            $errors['code'] = 'error_attribute_code_invalid';
        } elseif (Attribute::where('code', '=', $values['code'])->count() > 0) {
            $errors['code'] = 'error_attribute_code_taken';
        }
    }

    private function validateNumberConfig(array &$values, array &$errors): void
    {
        if (mb_strlen($values['unit']) > self::UNIT_MAX) {
            $errors['unit'] = 'error_attribute_unit_long';
        } elseif (preg_match('/[\p{C}]/u', $values['unit'])) {
            $errors['unit'] = 'error_attribute_unit_invalid';
        }

        if (!preg_match('/^\d$/', $values['number_scale']) || (int) $values['number_scale'] > self::SCALE_MAX) {
            $errors['number_scale'] = 'error_attribute_scale_invalid';
        }
    }

    private function validateGroup(array $values, array &$errors): void
    {
        if ($values['group_raw'] === '') {
            return;
        }

        // "New group": the name typed next to the list; the group is created together with the attribute.
        if ($values['group_raw'] === self::NEW_GROUP) {
            $error = $this->groups->nameError($values['new_group']);

            if ($error !== null) {
                $errors['new_group'] = $error;
            }

            return;
        }

        if ($values['group_id'] === null || AttributeGroup::find($values['group_id']) === null) {
            $errors['group_id'] = 'error_attribute_group_invalid';
        }
    }

    private function validateSort(string $raw, string $field, array &$errors): void
    {
        if ($raw !== '' && (!preg_match('/^-?\d{1,6}$/', $raw) || abs((int) $raw) > self::SORT_LIMIT)) {
            $errors[$field] = 'error_sort_invalid';
        }
    }

    private function validateCategories(array $values, array &$errors): void
    {
        if ($values['category_invalid']) {
            $errors['category_ids'] = 'error_attribute_category_invalid';

            return;
        }

        if ($values['category_ids'] === []) {
            return;
        }

        $found = Category::whereIn('id', $values['category_ids'])->count();

        if ($found !== count($values['category_ids'])) {
            $errors['category_ids'] = 'error_attribute_category_invalid';
        }
    }

    /**
     * Checks the value rows of the form and the "new values" list; fills value_rows and new_value_labels.
     *
     * @param array<int, array> $stored rows of the attribute as stored (for the codes and the usage)
     */
    private function validateValues(array &$values, array $stored, array &$errors): void
    {
        $byId = [];

        foreach ($stored as $row) {
            $byId[$row['id']] = $row;
        }

        $rows = [];
        $seen = [];

        foreach ($values['posted_rows'] as $posted) {
            $base = $byId[$posted['id']] ?? null;

            if ($base === null) {
                continue; // not a value of this attribute
            }

            $row = [
                'id' => $base['id'],
                'code' => $base['code'],
                'label' => $posted['label'],
                'swatch' => $posted['swatch'],
                'sort_order' => 0,
                'delete' => $posted['delete'],
                'used' => $base['used'],
            ];

            if ($posted['sort_raw'] !== '' && (!preg_match('/^-?\d{1,6}$/', $posted['sort_raw']) || abs((int) $posted['sort_raw']) > self::SORT_LIMIT)) {
                $errors['values'] = 'error_sort_invalid';
            } else {
                $row['sort_order'] = (int) $posted['sort_raw'];
            }

            if ($row['delete']) {
                if ($row['used'] > 0) {
                    $errors['values'] = 'error_attribute_value_in_use';
                }
            } else {
                $this->validateLabel($row['label'], $errors);

                if ($row['swatch'] !== '' && !preg_match('/^#[0-9a-f]{6}$/', $row['swatch'])) {
                    $errors['values'] = 'error_attribute_swatch_invalid';
                }

                $key = mb_strtolower($row['label'], 'UTF-8');

                if ($row['label'] !== '' && isset($seen[$key])) {
                    $errors['values'] = 'error_attribute_value_duplicate';
                }

                $seen[$key] = true;
            }

            $rows[] = $row;
        }

        // Rows that were not posted (e.g. a hand-made request) stay unchanged.
        $postedIds = array_column($rows, 'id');

        foreach ($stored as $row) {
            if (!in_array($row['id'], $postedIds, true)) {
                $rows[] = $row;
                $seen[mb_strtolower($row['label'], 'UTF-8')] = true;
            }
        }

        $new = [];
        $lines = array_filter(array_map(
            fn (string $l) => trim(preg_replace('/\s+/u', ' ', $l) ?? $l),
            explode("\n", $values['new_values'])
        ), fn (string $l) => $l !== '');

        if (count($lines) > self::NEW_VALUES_MAX) {
            $errors['new_values'] = 'error_attribute_too_many_values';
        }

        foreach ($lines as $label) {
            $this->validateLabel($label, $errors, 'new_values');
            $key = mb_strtolower($label, 'UTF-8');

            if (isset($seen[$key])) {
                $errors['new_values'] = 'error_attribute_value_duplicate';
            }

            $seen[$key] = true;
            $new[] = $label;
        }

        $values['value_rows'] = $rows;
        $values['new_value_labels'] = $new;
    }

    private function validateLabel(string $label, array &$errors, string $field = 'values'): void
    {
        if ($label === '') {
            $errors[$field] = 'error_attribute_value_required';
        } elseif (preg_match('/[\p{C}]/u', $label)) {
            $errors[$field] = 'error_attribute_value_invalid';
        } elseif (mb_strlen($label) > self::LABEL_MAX) {
            $errors[$field] = 'error_attribute_value_long';
        }
    }

    /**
     * The translated labels of the existing values (value_translations[<value id>][<language>] = text).
     *
     * @param array<int, array{id: int}> $stored the values of the attribute; the others are ignored
     * @return array{rows: array<int, array<string, array<string, ?string>>>, errors: array<string, array{code: string, params: array<string, int|string>}>}
     *   rows: value id => language => label; errors: "<value id>.<language>.label" => translation key and its values
     */
    private function cleanValueTranslations(array $input, array $stored): array
    {
        $posted = is_array($input['value_translations'] ?? null) ? $input['value_translations'] : [];
        $rows = [];
        $errors = [];

        foreach ($stored as $row) {
            $perLanguage = $posted[$row['id']] ?? null;

            if (!is_array($perLanguage)) {
                continue;
            }

            $wrapped = [];

            foreach ($perLanguage as $language => $text) {
                $wrapped[(string) $language] = ['label' => $text];
            }

            $clean = $this->translations->clean(TranslationSchema::ATTRIBUTE_VALUE, $wrapped);

            if ($clean['rows'] !== []) {
                $rows[$row['id']] = $clean['rows'];
            }

            foreach ($clean['errors'] as $key => $error) {
                $errors[$row['id'] . '.' . $key] = $error;
            }
        }

        return ['rows' => $rows, 'errors' => $errors];
    }

    /**
     * Saves the translations of the attribute and of its values that are kept (a deleted value takes its translations with it).
     *
     * @param array<string, array<string, ?string>> $attributeRows
     * @param array<int, array<string, array<string, ?string>>> $valueRows
     */
    private function saveTranslations(int $attributeId, array $values, array $attributeRows, array $valueRows): void
    {
        $this->translations->save(TranslationSchema::ATTRIBUTE, $attributeId, $attributeRows);
        $kept = [];

        foreach ($values['value_rows'] as $row) {
            if (!$row['delete']) {
                $kept[$row['id']] = true;
            }
        }

        foreach ($valueRows as $valueId => $rows) {
            if (isset($kept[$valueId])) {
                $this->translations->save(TranslationSchema::ATTRIBUTE_VALUE, $valueId, $rows);
            }
        }
    }

    /** @return ?array{0: string, 1: string} [field, translation key] of a UNIQUE violation */
    private function duplicateKey(\RuntimeException $e): ?array
    {
        $previous = $e->getPrevious();

        if (!$previous instanceof \PDOException || (int) ($previous->errorInfo[1] ?? 0) !== 1062) {
            return null;
        }

        $message = (string) ($previous->errorInfo[2] ?? '');

        return match (true) {
            str_contains($message, 'attributes_code_unique') => ['code', 'error_attribute_code_taken'],
            str_contains($message, 'attributes_name_unique') => ['name', 'error_attribute_name_taken'],
            default => ['values', 'error_attribute_value_duplicate'],
        };
    }
}
