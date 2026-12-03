<?php

namespace App\Services;

use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\TransactionManager;

/** Tax classes of products (table tax_classes): "Standard", "Reduced", "Zero"… A product without a class has the default one. */
class TaxClassService
{
    public const NAME_MAX = 100;

    /** @return array<int,array{id:int,name:string,is_default:bool,products:int,rates:int}> */
    public function all(): array
    {
        $classes = Connection::getQuotedTableName('tax_classes');
        $products = Connection::getQuotedTableName('products');
        $rates = Connection::getQuotedTableName('tax_rates');
        $rows = Connection::getInstance()->query(
            "SELECT c.id, c.name, c.is_default,
                    (SELECT COUNT(*) FROM {$products} p WHERE p.tax_class_id = c.id) AS products,
                    (SELECT COUNT(*) FROM {$rates} r WHERE r.tax_class_id = c.id) AS rates
               FROM {$classes} c ORDER BY c.is_default DESC, c.sort_order, c.name"
        )->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(fn (array $r): array => [
            'id' => (int) $r['id'], 'name' => (string) $r['name'], 'is_default' => (int) $r['is_default'] === 1,
            'products' => (int) $r['products'], 'rates' => (int) $r['rates'],
        ], $rows);
    }

    public function find(int $id): ?array
    {
        foreach ($this->all() as $class) {
            if ($class['id'] === $id) {
                return $class;
            }
        }

        return null;
    }

    public function exists(int $id): bool
    {
        $table = Connection::getQuotedTableName('tax_classes');
        $stmt = Connection::getInstance()->prepare("SELECT COUNT(*) FROM {$table} WHERE id = ?");
        $stmt->execute([$id]);

        return (int) $stmt->fetchColumn() > 0;
    }

    /** The class of products that have none; null when the table is empty (or does not exist yet). */
    public function defaultId(): ?int
    {
        try {
            $table = Connection::getQuotedTableName('tax_classes');
            $id = Connection::getInstance()->query("SELECT id FROM {$table} WHERE is_default = 1 ORDER BY id LIMIT 1")->fetchColumn();
        } catch (\PDOException) {
            return null;
        }

        return $id === false ? null : (int) $id;
    }

    /**
     * Class of each product: product id => class id (the default class where the product has none).
     *
     * @param int[] $productIds
     * @return array<int,int>
     */
    public function classIdsForProducts(array $productIds): array
    {
        $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds), fn (int $id): bool => $id > 0)));
        $map = [];

        if ($productIds === []) {
            return $map;
        }

        $default = $this->defaultId();
        $table = Connection::getQuotedTableName('products');
        $stmt = Connection::getInstance()->prepare("SELECT id, tax_class_id FROM {$table} WHERE id IN (" . implode(',', array_fill(0, count($productIds), '?')) . ')');
        $stmt->execute($productIds);

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $class = $row['tax_class_id'] !== null ? (int) $row['tax_class_id'] : $default;

            if ($class !== null) {
                $map[(int) $row['id']] = $class;
            }
        }

        return $map;
    }

    /**
     * Options of the "tax class" drop-down of a product form: "" = the default class.
     *
     * @return array<int,array{value:string,label:string}>
     */
    public function options(string $defaultLabel): array
    {
        $options = [];
        $all = $this->all();

        foreach ($all as $class) {
            if ($class['is_default']) {
                $options[] = ['value' => '', 'label' => sprintf($defaultLabel, $class['name'])];
            }
        }

        foreach ($all as $class) {
            $options[] = ['value' => (string) $class['id'], 'label' => $class['name']];
        }

        return $options;
    }

    /** @return array{name:string,is_default:bool} */
    public function emptyValues(): array
    {
        return ['name' => '', 'is_default' => false];
    }

    /**
     * @param array $input raw $_POST: name, is_default
     * @return array{saved: bool, id: ?int, errors: array<string,string>, params: array<string,array>, values: array}
     */
    public function save(?int $id, array $input): array
    {
        $name = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x00-\x1F\x7F]+/u', ' ', is_string($input['name'] ?? null) ? $input['name'] : '') ?? '') ?? '');
        $values = ['name' => $name, 'is_default' => !empty($input['is_default'])];
        $errors = [];
        $params = [];
        $current = $id !== null ? $this->find($id) : null;

        if ($id !== null && $current === null) {
            return ['saved' => false, 'id' => $id, 'errors' => ['name' => 'error_tax_class_not_found'], 'params' => [], 'values' => $values];
        }

        if ($name === '') {
            $errors['name'] = 'error_tax_class_name_required';
        } elseif (mb_strlen($name) > self::NAME_MAX) {
            $errors['name'] = 'error_tax_too_long';
            $params['name'] = ['max' => self::NAME_MAX];
        } else {
            foreach ($this->all() as $other) {
                if ($other['id'] !== $id && mb_strtolower($other['name']) === mb_strtolower($name)) {
                    $errors['name'] = 'error_tax_class_name_exists';
                }
            }
        }

        // The default class cannot be un-defaulted: another one has to be made the default instead.
        if ($current !== null && $current['is_default'] && !$values['is_default']) {
            $errors['is_default'] = 'error_tax_class_default_required';
        }

        if ($errors !== []) {
            return ['saved' => false, 'id' => $id, 'errors' => $errors, 'params' => $params, 'values' => $values];
        }

        $table = Connection::getQuotedTableName('tax_classes');
        $pdo = Connection::getInstance();
        $first = $this->defaultId() === null;

        TransactionManager::transaction(function () use (&$id, $pdo, $table, $name, $values, $first) {
            $makeDefault = $values['is_default'] || $first;

            if ($makeDefault) {
                $pdo->exec("UPDATE {$table} SET is_default = 0");
            }

            if ($id === null) {
                $next = (int) $pdo->query("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM {$table}")->fetchColumn();
                $pdo->prepare("INSERT INTO {$table} (name, is_default, sort_order) VALUES (?, ?, ?)")->execute([$name, $makeDefault ? 1 : 0, min($next, 65535)]);
                $id = (int) $pdo->lastInsertId();
            } else {
                $pdo->prepare("UPDATE {$table} SET name = ?" . ($makeDefault ? ', is_default = 1' : '') . ' WHERE id = ?')->execute([$name, $id]);
            }
        });

        return ['saved' => true, 'id' => $id, 'errors' => [], 'params' => [], 'values' => $values];
    }

    /** @return string|null an error key, null when deleted */
    public function delete(int $id): ?string
    {
        $class = $this->find($id);

        if ($class === null) {
            return 'error_tax_class_not_found';
        }

        if ($class['is_default']) {
            return 'error_tax_class_delete_default';
        }

        $classes = Connection::getQuotedTableName('tax_classes');
        $products = Connection::getQuotedTableName('products');
        $pdo = Connection::getInstance();

        // Its products fall back to the default class; its rates go with it (foreign key).
        TransactionManager::transaction(function () use ($pdo, $classes, $products, $id) {
            $pdo->prepare("UPDATE {$products} SET tax_class_id = NULL WHERE tax_class_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM {$classes} WHERE id = ?")->execute([$id]);
        });

        return null;
    }
}
