<?php

declare(strict_types=1);

namespace App\Services;

use App\Inventory\InventoryEvents;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\TransactionManager;

/**
 * Stock locations (warehouses, shops, shelves): the list, the form and the rules. Every field is validated here;
 * the answer of a failed save is the translation key of the message, the field and the values to show again.
 */
class StockLocationService
{
    public const CODE_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,31}$/';
    public const NAME_MAX = 120;
    public const ADDRESS_MAX = 255;
    public const EXTERNAL_MAX = 64;
    public const PRIORITY_MAX = 9999;

    /**
     * Every location with the number of SKUs it holds and their total quantity.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $locations = Connection::getQuotedTableName('stock_locations');
        $items = Connection::getQuotedTableName('stock_location_items');
        $rows = Connection::getInstance()->query(
            "SELECT l.*, COALESCE(s.skus, 0) AS skus, COALESCE(s.quantity, 0) AS quantity
               FROM {$locations} l
               LEFT JOIN (SELECT location_id, COUNT(*) AS skus, SUM(on_hand) AS quantity FROM {$items} WHERE on_hand > 0 GROUP BY location_id) s ON s.location_id = l.id
              ORDER BY l.is_default DESC, l.is_active DESC, l.priority ASC, l.id ASC"
        )->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(fn (array $row): array => $this->cast($row) + ['skus' => (int) $row['skus'], 'quantity' => (int) $row['quantity']], $rows);
    }

    /** @return list<array<string, mixed>> */
    public function active(): array
    {
        return array_values(array_filter($this->all(), static fn (array $l): bool => $l['is_active']));
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $stmt = Connection::getInstance()->prepare('SELECT * FROM ' . Connection::getQuotedTableName('stock_locations') . ' WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $this->cast($row);
    }

    /** @return array<string, mixed>|null */
    public function findByCode(string $code): ?array
    {
        $stmt = Connection::getInstance()->prepare('SELECT * FROM ' . Connection::getQuotedTableName('stock_locations') . ' WHERE code = ?');
        $stmt->execute([$code]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $this->cast($row);
    }

    /**
     * Creates a location ($id null) or changes one.
     *
     * @param array<string, mixed> $input
     * @return array{error: ?string, params: array<string, scalar>, field: ?string, values: array<string, string>, id: ?int}
     */
    public function save(?int $id, array $input): array
    {
        $text = static fn (string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';
        $values = [
            'code' => strtolower($text('code')),
            'name' => $text('name'),
            'address' => $text('address'),
            'priority' => $text('priority') === '' ? '100' : $text('priority'),
            'external_id' => $text('external_id'),
            'is_active' => !empty($input['is_active']) ? '1' : '0',
        ];
        $fail = static fn (string $error, string $field, array $params = []): array => ['error' => $error, 'params' => $params, 'field' => $field, 'values' => $values, 'id' => null];
        $current = $id !== null ? $this->find($id) : null;

        if ($id !== null && $current === null) {
            return $fail('error_location_unknown', 'code');
        }

        if ($current !== null) {
            $values['code'] = $current['code'];   // the code is the stable name used by integrations: it is set once
        }

        if (preg_match(self::CODE_PATTERN, $values['code']) !== 1) {
            return $fail('error_location_code_invalid', 'code', ['max' => 32]);
        }

        $isDefault = $current !== null && $current['is_default'];

        if ($values['name'] === '' && !$isDefault) {
            return $fail('error_location_name_required', 'name');
        }

        if (mb_strlen($values['name']) > self::NAME_MAX) {
            return $fail('error_location_name_long', 'name', ['max' => self::NAME_MAX]);
        }

        if (mb_strlen($values['address']) > self::ADDRESS_MAX) {
            return $fail('error_location_address_long', 'address', ['max' => self::ADDRESS_MAX]);
        }

        if (preg_match('/^-?\d{1,4}$/', $values['priority']) !== 1 || abs((int) $values['priority']) > self::PRIORITY_MAX) {
            return $fail('error_location_priority_invalid', 'priority', ['max' => self::PRIORITY_MAX]);
        }

        if ($values['external_id'] !== '' && (mb_strlen($values['external_id']) > self::EXTERNAL_MAX || preg_match('/^[\x21-\x7E]+$/', $values['external_id']) !== 1)) {
            return $fail('error_location_external_invalid', 'external_id', ['max' => self::EXTERNAL_MAX]);
        }

        if ($isDefault && $values['is_active'] !== '1') {
            return $fail('error_location_default_inactive', 'is_active');
        }

        $existing = $this->findByCode($values['code']);

        if ($existing !== null && $existing['id'] !== $id) {
            return $fail('error_location_code_taken', 'code');
        }

        $pdo = Connection::getInstance();
        $table = Connection::getQuotedTableName('stock_locations');
        $external = $values['external_id'] !== '' ? $values['external_id'] : null;
        $address = $values['address'] !== '' ? $values['address'] : null;

        if ($id === null) {
            $pdo->prepare("INSERT INTO {$table} (code, name, address, is_default, is_active, priority, external_id) VALUES (?, ?, ?, 0, ?, ?, ?)")
                ->execute([$values['code'], $values['name'], $address, (int) $values['is_active'], (int) $values['priority'], $external]);
            $id = (int) $pdo->lastInsertId();
        } else {
            $pdo->prepare("UPDATE {$table} SET name = ?, address = ?, is_active = ?, priority = ?, external_id = ? WHERE id = ?")
                ->execute([$values['name'], $address, (int) $values['is_active'], (int) $values['priority'], $external, $id]);
        }

        $saved = $this->find($id);

        if ($saved !== null) {
            InventoryEvents::locationSaved($saved);
        }

        return ['error' => null, 'params' => [], 'field' => null, 'values' => $values, 'id' => $id];
    }

    /** The location becomes the default one (it receives goods when none is chosen). Returns the translation key of an error, or null. */
    public function makeDefault(int $id): ?string
    {
        $location = $this->find($id);

        if ($location === null) {
            return 'error_location_unknown';
        }

        if (!$location['is_active']) {
            return 'error_location_default_inactive';
        }

        TransactionManager::transaction(function () use ($id): void {
            $pdo = Connection::getInstance();
            $table = Connection::getQuotedTableName('stock_locations');
            $pdo->exec("UPDATE {$table} SET is_default = 0 WHERE is_default = 1");
            $pdo->prepare("UPDATE {$table} SET is_default = 1 WHERE id = ?")->execute([$id]);
        });

        $saved = $this->find($id);

        if ($saved !== null) {
            InventoryEvents::locationSaved($saved);
        }

        return null;
    }

    /** Deletes an empty location that is not the default one. Returns the translation key of an error, or null. */
    public function delete(int $id): ?string
    {
        $location = $this->find($id);

        if ($location === null) {
            return 'error_location_unknown';
        }

        if ($location['is_default']) {
            return 'error_location_delete_default';
        }

        $error = TransactionManager::transaction(function () use ($id): ?string {
            $pdo = Connection::getInstance();
            $stmt = $pdo->prepare('SELECT COALESCE(SUM(on_hand), 0) FROM ' . Connection::getQuotedTableName('stock_location_items') . ' WHERE location_id = ? FOR UPDATE');
            $stmt->execute([$id]);

            if ((int) $stmt->fetchColumn() !== 0) {
                return 'error_location_not_empty';
            }

            $pdo->prepare('DELETE FROM ' . Connection::getQuotedTableName('stock_locations') . ' WHERE id = ?')->execute([$id]);

            return null;
        });

        if ($error === null) {
            InventoryEvents::locationDeleted($location);
        }

        return $error;
    }

    /**
     * For integrations: the location with this code, created when it does not exist yet.
     *
     * @return array<string, mixed>
     */
    public function ensure(string $code, string $name, ?string $externalId = null): array
    {
        $code = strtolower(trim($code));
        $found = $this->findByCode($code);

        if ($found !== null) {
            return $found;
        }

        $result = $this->save(null, ['code' => $code, 'name' => $name, 'external_id' => $externalId ?? '', 'is_active' => '1']);

        if ($result['error'] !== null || $result['id'] === null) {
            throw new \InvalidArgumentException((string) $result['error']);
        }

        return (array) $this->find($result['id']);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function cast(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'code' => (string) $row['code'],
            'name' => (string) $row['name'],
            'address' => $row['address'] !== null ? (string) $row['address'] : '',
            'is_default' => (bool) $row['is_default'],
            'is_active' => (bool) $row['is_active'],
            'priority' => (int) $row['priority'],
            'external_id' => $row['external_id'] !== null ? (string) $row['external_id'] : '',
        ];
    }
}
