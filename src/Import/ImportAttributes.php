<?php

declare(strict_types=1);

namespace App\Import;

use App\Attributes\AttributeType;
use App\Services\ProductAttributeService;

/**
 * The "attr_<code>" columns of the product CSV: the static attributes of a product.
 *
 * A cell holds 1 or 0 (boolean), a number, one value (select) or several values separated by "|" (multiselect).
 * An empty cell keeps what the product has, "-" removes the attribute from the product. The attribute itself must exist;
 * a new value of a select / multiselect attribute is created when its row is written.
 */
final class ImportAttributes
{
    public const PREFIX = 'attr_';
    public const REMOVE = '-';

    /** @var ?array<int, array<string,mixed>> */
    private ?array $definitions = null;

    /** @var ?array<string, ?int> column => attribute id; null = two codes give the same column name */
    private ?array $columns = null;

    public function __construct(private ProductAttributeService $attributes)
    {
    }

    /** @return list<string> the column names, in the order of the attribute dictionary */
    public function columns(): array
    {
        return array_keys($this->map());
    }

    /** Forget what was read from the database (after a rolled back transaction). */
    public function reset(): void
    {
        $this->definitions = null;
    }

    /** @return array<string,int> opt_ column => attribute id, for the attributes that can be options */
    public function optionColumns(): array
    {
        $columns = [];

        foreach ($this->map() as $column => $id) {
            if ($id !== null && AttributeType::from($this->definitions()[$id]['type'])->canBeOption()) {
                $columns[ImportVariants::PREFIX . substr($column, strlen(self::PREFIX))] = $id;
            }
        }

        return $columns;
    }

    /**
     * @param array<string,string> $row
     * @return array{
     *   input: ?array<int, array<string,mixed>>, errors: list<array{column: string, code: string, params: array<string,scalar>}>,
     *   new: list<array{id: int, column: string, label: string, name: string}>
     * } input: the "attr" part of the product form (null = the row says nothing about attributes); new: values to create
     */
    public function read(array $row, ?int $productId): array
    {
        $errors = [];
        $new = [];
        $cells = [];
        $map = $this->map();

        foreach ($row as $column => $text) {
            $column = (string) $column;
            $text = trim((string) $text);

            if ($text === '' || !str_starts_with($column, self::PREFIX)) {
                continue;
            }

            if (!array_key_exists($column, $map)) {
                $errors[] = ['column' => $column, 'code' => 'import_error_attribute_unknown', 'params' => []];
            } elseif ($map[$column] === null) {
                $errors[] = ['column' => $column, 'code' => 'import_error_attribute_ambiguous', 'params' => []];
            } else {
                $cells[$column] = $text;
            }
        }

        if ($cells === []) {
            return ['input' => null, 'errors' => $errors, 'new' => []];
        }

        $input = $productId !== null ? $this->stored($productId) : [];

        foreach ($cells as $column => $text) {
            $id = (int) $map[$column];
            $definition = $this->definitions()[$id];

            if ($text === self::REMOVE) {
                unset($input[$id]);

                continue;
            }

            switch (AttributeType::from($definition['type'])) {
                case AttributeType::Boolean:
                    if ($text === '1' || $text === '0') {
                        $input[$id] = ['on' => '1', 'value' => $text];
                    } else {
                        $errors[] = ['column' => $column, 'code' => 'import_error_attribute_flag', 'params' => []];
                    }
                    break;

                case AttributeType::Number:
                    $input[$id] = ['on' => '1', 'value' => preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $text) ?? $text];
                    break;

                case AttributeType::Select:
                case AttributeType::Multiselect:
                    $multiple = $definition['type'] === AttributeType::Multiselect->value;
                    $labels = array_values(array_filter(array_map(
                        static fn (string $part): string => trim(preg_replace('/\s+/u', ' ', $part) ?? $part),
                        explode('|', $text)
                    ), static fn (string $part): bool => $part !== ''));

                    if (!$multiple && count($labels) > 1) {
                        $errors[] = ['column' => $column, 'code' => 'import_error_attribute_single', 'params' => []];
                        break;
                    }

                    $ids = [];

                    foreach ($labels as $label) {
                        $valueId = $this->attributes->findValue($id, $label);

                        if ($valueId !== null) {
                            $ids[] = (string) $valueId;
                        } elseif (mb_strlen($label) > ProductAttributeService::LABEL_MAX || preg_match('/\p{C}/u', $label)) {
                            $errors[] = ['column' => $column, 'code' => 'import_error_attribute_value', 'params' => ['max' => ProductAttributeService::LABEL_MAX]];
                        } else {
                            $new[] = ['id' => $id, 'column' => $column, 'label' => $label, 'name' => $definition['name']];
                        }
                    }

                    // the new ones are added by create(); until then the check of the row works without them
                    $input[$id] = $multiple ? ['on' => '1', 'values' => $ids] : ['on' => '1', 'value' => $ids[0] ?? ''];
                    break;
            }
        }

        return ['input' => $input, 'errors' => $errors, 'new' => $new];
    }

    /**
     * Creates the new values and puts them into the form input.
     *
     * @param array<int, array<string,mixed>> $input
     * @param list<array{id: int, column: string, label: string, name: string}> $new
     * @return array<int, array<string,mixed>>
     */
    public function create(array $input, array $new): array
    {
        foreach ($new as $value) {
            // two spellings of one value in a cell ("Red|red") must not create it twice
            $id = $this->attributes->findValue($value['id'], $value['label']) ?? $this->attributes->addValue($value['id'], $value['label']);
            $this->definitions = null;

            if (isset($input[$value['id']]['values'])) {
                $input[$value['id']]['values'][] = (string) $id;
            } else {
                $input[$value['id']]['value'] = (string) $id;
            }
        }

        return $input;
    }

    /** The column an error of the product form ("attr_<id>") belongs to, and the values of its message. @return array{0: string, 1: array<string,scalar>} */
    public function column(int $id): array
    {
        $column = array_search($id, $this->map(), true);

        return [$column === false ? '' : $column, ['scale' => (int) ($this->definitions()[$id]['scale'] ?? 0)]];
    }

    /**
     * What the product has now, in the shape of the form and in its order.
     *
     * @return array<int, array<string,mixed>>
     */
    private function stored(int $productId): array
    {
        $values = $this->attributes->valuesOf($productId, $this->definitions());
        $input = [];

        foreach ($this->attributes->staticIds($productId) as $id) {
            if (isset($values[$id])) {
                $input[$id] = is_array($values[$id]) ? ['on' => '1', 'values' => $values[$id]] : ['on' => '1', 'value' => $values[$id]];
            }
        }

        return $input;
    }

    /** @return array<int, array<string,mixed>> */
    private function definitions(): array
    {
        return $this->definitions ??= $this->attributes->definitions();
    }

    /** @return array<string, ?int> */
    private function map(): array
    {
        if ($this->columns === null) {
            $this->columns = [];

            foreach ($this->attributes->codes() as $id => $code) {
                if (!isset($this->definitions()[$id])) {
                    continue;
                }

                $column = CsvText::columnName(self::PREFIX . $code);
                $this->columns[$column] = array_key_exists($column, $this->columns) ? null : $id;
            }
        }

        return $this->columns;
    }
}
