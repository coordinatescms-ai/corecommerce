<?php

namespace App\Services;

use App\Attributes\AttributeType;
use App\Models\Category;
use App\Support\Slugger;
use CoreCommerce\Core\Database\Connection;

/**
 * Static attributes of a product (the "Attributes" section of the product form).
 * Form field names: attr[ID][on] = 1 (the row is used), attr[ID][value] (boolean / select / number),
 * attr[ID][values][] (multiselect). Rows that are off, unknown or are OPTION attributes of the product are ignored.
 * Errors are translation keys indexed by "attr_<id>".
 */
class ProductAttributeService
{
    public const NUMBER_INTEGER_DIGITS = 13;
    public const LABEL_MAX = 150;
    private const CODE_MAX = 64;

    /** @return array<int,string> attribute id => code, in the order of the dictionary */
    public function codes(): array
    {
        $table = Connection::getQuotedTableName('attributes');

        return array_map('strval', Connection::getInstance()->query("SELECT id, code FROM {$table} ORDER BY sort_order, name")->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    /** The value with this label (compared like the unique index of the table, so case does not matter). */
    public function findValue(int $attributeId, string $label): ?int
    {
        $table = Connection::getQuotedTableName('attribute_values');
        $stmt = Connection::getInstance()->prepare("SELECT id FROM {$table} WHERE attribute_id = ? AND label = ? LIMIT 1");
        $stmt->execute([$attributeId, $label]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** Adds a value to the end of the list of a select / multiselect attribute. */
    public function addValue(int $attributeId, string $label): int
    {
        $pdo = Connection::getInstance();
        $table = Connection::getQuotedTableName('attribute_values');
        $stmt = $pdo->prepare("SELECT code, sort_order FROM {$table} WHERE attribute_id = ?");
        $stmt->execute([$attributeId]);
        $codes = [];
        $sort = 0;

        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$code, $order]) {
            $codes[mb_strtolower((string) $code)] = true;
            $sort = max($sort, (int) $order);
        }

        $base = Slugger::slug($label, self::CODE_MAX);
        $base = $base !== '' ? $base : 'value';
        $code = $base;

        for ($i = 2; isset($codes[$code]); $i++) {
            $suffix = '-' . $i;
            $code = substr($base, 0, self::CODE_MAX - strlen($suffix)) . $suffix;
        }

        $pdo->prepare("INSERT INTO {$table} (attribute_id, code, label, sort_order) VALUES (?, ?, ?, ?)")
            ->execute([$attributeId, $code, $label, $sort + 10]);

        return (int) $pdo->lastInsertId();
    }

    /** @return int[] the static attributes of the product, in their order */
    public function staticIds(int $productId): array
    {
        $table = Connection::getQuotedTableName('product_attributes');
        $stmt = Connection::getInstance()->prepare("SELECT attribute_id FROM {$table} WHERE product_id = ? AND role = 'static' ORDER BY sort_order, attribute_id");
        $stmt->execute([$productId]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Whole dictionary for the form, in display order (group, attribute order).
     *
     * @return array<int, array{id: int, name: string, type: string, unit: string, scale: int, group: string, values: array<int, array{id: int, label: string}>}>
     */
    public function definitions(): array
    {
        $attributes = Connection::getQuotedTableName('attributes');
        $groups = Connection::getQuotedTableName('attribute_groups');
        $values = Connection::getQuotedTableName('attribute_values');
        $pdo = Connection::getInstance();

        $rows = $pdo->query(
            "SELECT a.id, a.name, a.type, a.unit, a.number_scale, g.name AS group_name
               FROM {$attributes} a LEFT JOIN {$groups} g ON g.id = a.group_id
              ORDER BY (g.id IS NULL), g.sort_order, g.name, a.sort_order, a.name"
        )->fetchAll(\PDO::FETCH_ASSOC);

        $valueRows = [];

        foreach ($pdo->query("SELECT id, attribute_id, label FROM {$values} ORDER BY sort_order, label")->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $valueRows[(int) $row['attribute_id']][] = ['id' => (int) $row['id'], 'label' => (string) $row['label']];
        }

        $definitions = [];

        foreach ($rows as $row) {
            $type = AttributeType::tryFrom((string) $row['type']);

            if ($type === null) {
                continue;
            }

            $id = (int) $row['id'];
            $definitions[$id] = [
                'id' => $id,
                'name' => (string) $row['name'],
                'type' => $type->value,
                'unit' => (string) ($row['unit'] ?? ''),
                'scale' => (int) $row['number_scale'],
                'group' => (string) ($row['group_name'] ?? ''),
                'values' => $type->hasValues() ? ($valueRows[$id] ?? []) : [],
            ];
        }

        return $definitions;
    }

    /**
     * Attributes offered for each category, inherited from the parent categories (admin binding only).
     *
     * @return array<int, int[]> category id => attribute ids
     */
    public function categoryMap(): array
    {
        $table = Connection::getQuotedTableName('category_attributes');
        $own = [];

        foreach (Connection::getInstance()->query("SELECT category_id, attribute_id FROM {$table} ORDER BY sort_order, attribute_id")->fetchAll(\PDO::FETCH_NUM) as [$categoryId, $attributeId]) {
            $own[(int) $categoryId][] = (int) $attributeId;
        }

        if ($own === []) {
            return [];
        }

        $parents = [];

        foreach (Category::all() as $category) {
            $parents[(int) $category->id] = $category->parent_id !== null ? (int) $category->parent_id : null;
        }

        $map = [];

        foreach (array_keys($parents) as $categoryId) {
            $ids = [];
            $seen = [];

            for ($current = $categoryId; $current !== null && !isset($seen[$current]); $current = $parents[$current] ?? null) {
                $seen[$current] = true;

                foreach ($own[$current] ?? [] as $attributeId) {
                    $ids[$attributeId] = true;
                }
            }

            if ($ids !== []) {
                $map[$categoryId] = array_keys($ids);
            }
        }

        return $map;
    }

    /** @return int[] attributes the product uses as OPTIONS (they generate variants, not edited here) */
    public function optionIds(int $productId): array
    {
        $table = Connection::getQuotedTableName('product_attributes');
        $stmt = Connection::getInstance()->prepare("SELECT attribute_id FROM {$table} WHERE product_id = ? AND role = 'option'");
        $stmt->execute([$productId]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Stored static values of the product in the shape of the form.
     * boolean: '1'|'0'; select: value id string; multiselect: string[]; number: string.
     *
     * @return array<int, string|string[]> attribute id => value
     */
    public function valuesOf(int $productId, array $definitions): array
    {
        $pdo = Connection::getInstance();
        $bindings = Connection::getQuotedTableName('product_attributes');
        $stmt = $pdo->prepare("SELECT attribute_id FROM {$bindings} WHERE product_id = ? AND role = 'static'");
        $stmt->execute([$productId]);
        $static = array_flip(array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN)));
        $result = [];

        $choices = Connection::getQuotedTableName('product_attribute_choices');
        $stmt = $pdo->prepare("SELECT attribute_id, value_id FROM {$choices} WHERE product_id = ? ORDER BY value_id");
        $stmt->execute([$productId]);

        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$attributeId, $valueId]) {
            $attributeId = (int) $attributeId;

            if (!isset($static[$attributeId], $definitions[$attributeId])) {
                continue;
            }

            if ($definitions[$attributeId]['type'] === AttributeType::Multiselect->value) {
                $result[$attributeId][] = (string) $valueId;
            } else {
                $result[$attributeId] = (string) $valueId;
            }
        }

        $numbers = Connection::getQuotedTableName('product_attribute_numbers');
        $stmt = $pdo->prepare("SELECT attribute_id, value FROM {$numbers} WHERE product_id = ?");
        $stmt->execute([$productId]);

        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$attributeId, $value]) {
            if (isset($static[(int) $attributeId], $definitions[(int) $attributeId])) {
                $scale = $definitions[(int) $attributeId]['scale'];
                $result[(int) $attributeId] = $scale > 0 ? number_format((float) $value, $scale, '.', '') : (string) (int) round((float) $value);
            }
        }

        $flags = Connection::getQuotedTableName('product_attribute_flags');
        $stmt = $pdo->prepare("SELECT attribute_id, value FROM {$flags} WHERE product_id = ?");
        $stmt->execute([$productId]);

        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$attributeId, $value]) {
            if (isset($static[(int) $attributeId], $definitions[(int) $attributeId])) {
                $result[(int) $attributeId] = (int) $value === 1 ? '1' : '0';
            }
        }

        return $result;
    }

    /**
     * Reads and validates the attribute part of the form.
     *
     * @param array<int,mixed> $definitions result of definitions()
     * @param int[] $optionIds attributes that are options of the product (ignored)
     * @return array{active: array<int,true>, values: array<int, string|string[]>, errors: array<string,string>}
     *         active: rows that were switched on; values: cleaned values of the form (also invalid ones, to show them again)
     */
    public function parse(mixed $input, array $definitions, array $optionIds = []): array
    {
        $active = [];
        $values = [];
        $errors = [];
        $input = is_array($input) ? $input : [];
        $skip = array_flip($optionIds);

        foreach ($input as $rawId => $row) {
            // PHP turns the numeric keys of attr[<id>] into integers.
            if (!is_array($row) || !is_int($rawId) || $rawId <= 0) {
                continue;
            }

            $id = $rawId;

            if (!isset($definitions[$id]) || isset($skip[$id]) || ($row['on'] ?? '') !== '1') {
                continue;
            }

            $definition = $definitions[$id];
            $active[$id] = true;

            switch (AttributeType::from($definition['type'])) {
                case AttributeType::Boolean:
                    $raw = is_string($row['value'] ?? null) ? $row['value'] : '';

                    if ($raw === '1' || $raw === '0') {
                        $values[$id] = $raw;
                    } elseif ($raw !== '') {
                        $errors['attr_' . $id] = 'error_product_attribute_invalid';
                    }
                    break;

                case AttributeType::Select:
                    $raw = is_string($row['value'] ?? null) ? $row['value'] : '';

                    if ($raw !== '') {
                        if (ctype_digit($raw) && $this->hasValue($definition, (int) $raw)) {
                            $values[$id] = (string) (int) $raw;
                        } else {
                            $errors['attr_' . $id] = 'error_product_attribute_invalid';
                        }
                    }
                    break;

                case AttributeType::Multiselect:
                    $raw = is_array($row['values'] ?? null) ? $row['values'] : [];
                    $picked = [];

                    foreach ($raw as $item) {
                        if (is_string($item) && ctype_digit($item) && $this->hasValue($definition, (int) $item)) {
                            $picked[(int) $item] = (string) (int) $item;
                        } else {
                            $errors['attr_' . $id] = 'error_product_attribute_invalid';
                        }
                    }

                    if ($picked !== []) {
                        $values[$id] = array_values($picked);
                    }
                    break;

                case AttributeType::Number:
                    $raw = is_string($row['value'] ?? null) ? trim(str_replace(',', '.', $row['value'])) : '';

                    if ($raw === '') {
                        break;
                    }

                    $values[$id] = $raw;

                    if (!preg_match('/^-?\d{1,' . self::NUMBER_INTEGER_DIGITS . '}(?:\.\d+)?$/', $raw)) {
                        $errors['attr_' . $id] = 'error_product_attribute_number';
                    } elseif (strlen(explode('.', $raw)[1] ?? '') > $definition['scale']) {
                        $errors['attr_' . $id] = 'error_product_attribute_scale';
                    } else {
                        $values[$id] = $this->normalizeNumber($raw, $definition['scale']);
                    }
                    break;
            }
        }

        return ['active' => $active, 'values' => $values, 'errors' => $errors];
    }

    /**
     * Replaces the STATIC attributes of the product (option bindings stay). Call it inside a transaction.
     *
     * @param array<int,mixed> $definitions
     * @param array<int, string|string[]> $values cleaned values from parse() (no errors)
     */
    public function save(int $productId, array $definitions, array $values): void
    {
        $pdo = Connection::getInstance();
        $bindings = Connection::getQuotedTableName('product_attributes');
        $choices = Connection::getQuotedTableName('product_attribute_choices');
        $numbers = Connection::getQuotedTableName('product_attribute_numbers');
        $flags = Connection::getQuotedTableName('product_attribute_flags');

        // Values go away with their binding (ON DELETE CASCADE).
        $pdo->prepare("DELETE FROM {$bindings} WHERE product_id = ? AND role = 'static'")->execute([$productId]);

        $bind = $pdo->prepare("INSERT INTO {$bindings} (product_id, attribute_id, role, sort_order) VALUES (?, ?, 'static', ?)");
        $order = 0;

        foreach ($values as $attributeId => $value) {
            if (!isset($definitions[$attributeId])) {
                continue;
            }

            $bind->execute([$productId, $attributeId, $order++]);

            switch (AttributeType::from($definitions[$attributeId]['type'])) {
                case AttributeType::Boolean:
                    $pdo->prepare("INSERT INTO {$flags} (product_id, attribute_id, value) VALUES (?, ?, ?)")
                        ->execute([$productId, $attributeId, $value === '1' ? 1 : 0]);
                    break;

                case AttributeType::Select:
                case AttributeType::Multiselect:
                    $stmt = $pdo->prepare("INSERT INTO {$choices} (product_id, attribute_id, value_id) VALUES (?, ?, ?)");

                    foreach ((array) $value as $valueId) {
                        $stmt->execute([$productId, $attributeId, (int) $valueId]);
                    }
                    break;

                case AttributeType::Number:
                    $pdo->prepare("INSERT INTO {$numbers} (product_id, attribute_id, value) VALUES (?, ?, ?)")
                        ->execute([$productId, $attributeId, (string) $value]);
                    break;
            }
        }
    }

    private function hasValue(array $definition, int $valueId): bool
    {
        foreach ($definition['values'] as $value) {
            if ($value['id'] === $valueId) {
                return true;
            }
        }

        return false;
    }

    /** "007.50" -> "7.50", "-0" -> "0", scale decimals kept as typed up to the scale. */
    private function normalizeNumber(string $raw, int $scale): string
    {
        $negative = str_starts_with($raw, '-');
        [$integer, $fraction] = array_pad(explode('.', ltrim($raw, '-'), 2), 2, '');
        $integer = ltrim($integer, '0');
        $integer = $integer === '' ? '0' : $integer;
        $fraction = $scale > 0 ? str_pad($fraction, $scale, '0') : '';
        $result = $integer . ($fraction !== '' ? '.' . $fraction : '');

        return ($negative && trim($result, '0.') !== '' ? '-' : '') . $result;
    }
}
