<?php

namespace App\Services;

use App\Inventory\StockException;
use App\Inventory\InventoryProviderInterface;
use CoreCommerce\Core\Database\Connection;

/** Admin side of the warehouse: the quick adjustment form, the stock list and the movement journal. */
class StockService
{
    public const PER_PAGE = 25;
    public const COMMENT_MAX = 255;
    public const SKU_MAX = 64;
    public const TYPES = ['add', 'subtract', 'set'];

    public function __construct(private InventoryProviderInterface $warehouse, private StockLocationService $locations)
    {
    }

    /** True when the active stock driver works with locations (otherwise the admin shows no location fields). */
    public function locationsEnabled(): bool
    {
        return in_array(InventoryProviderInterface::CAP_LOCATIONS, $this->warehouse->capabilities(), true);
    }

    public function canTransfer(): bool
    {
        return in_array(InventoryProviderInterface::CAP_TRANSFERS, $this->warehouse->capabilities(), true);
    }

    /**
     * The quick adjustment: SKU + quantity + type (add / subtract / set) + comment.
     *
     * @param array<string, mixed> $input
     * @return array{error: ?string, params: array<string, scalar>, field: ?string, values: array<string, string>, sku: ?string}
     */
    public function adjust(array $input, ?int $userId): array
    {
        $text = fn (string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';
        $values = ['sku' => $text('sku'), 'quantity' => $text('quantity'), 'type' => $text('type'), 'comment' => $text('comment'), 'location' => $text('location')];
        $fail = fn (string $error, string $field, array $params = []) => ['error' => $error, 'params' => $params, 'field' => $field, 'values' => $values, 'sku' => null];

        if ($values['sku'] === '') {
            return $fail('error_stock_sku_required', 'sku');
        }

        if (mb_strlen($values['sku']) > self::SKU_MAX) {
            return $fail('error_stock_sku_unknown', 'sku');
        }

        if (!in_array($values['type'], self::TYPES, true)) {
            return $fail('error_stock_type_invalid', 'type');
        }

        if (!preg_match('/^\d{1,9}$/', $values['quantity']) || ($values['type'] !== 'set' && (int) $values['quantity'] < 1)) {
            return $fail('error_stock_quantity_invalid', 'quantity', ['max' => 999999999]);
        }

        if (mb_strlen($values['comment']) > self::COMMENT_MAX) {
            return $fail('error_stock_comment_long', 'comment', ['max' => self::COMMENT_MAX]);
        }

        if ($values['location'] !== '' && !preg_match('/^\d{1,18}$/', $values['location'])) {
            return $fail('error_stock_location_unknown', 'location');
        }

        $variant = $this->findBySku($values['sku']);

        if ($variant === null) {
            return $fail('error_stock_sku_unknown', 'sku');
        }

        $locationId = $values['location'] !== '' && $this->locationsEnabled() ? (int) $values['location'] : null;
        $quantity = (int) $values['quantity'];
        $comment = $values['comment'] !== '' ? $values['comment'] : null;

        try {
            match ($values['type']) {
                'add' => $this->warehouse->receive($variant['id'], $quantity, $comment, $userId, null, $locationId),
                'subtract' => $this->warehouse->writeOff($variant['id'], $quantity, $comment, $userId, null, $locationId),
                'set' => $this->warehouse->correct($variant['id'], $quantity, $comment, $userId, null, $locationId),
            };
        } catch (StockException $e) {
            return $fail($e->getMessage(), in_array($e->getMessage(), ['error_stock_location_unknown', 'error_stock_location_inactive'], true) ? 'location' : 'quantity', $e->params());
        }

        return ['error' => null, 'params' => [], 'field' => null, 'values' => $values, 'sku' => $variant['sku']];
    }

    /**
     * Moves goods of one SKU from one location to another.
     *
     * @param array<string, mixed> $input
     * @return array{error: ?string, params: array<string, scalar>, field: ?string, values: array<string, string>, sku: ?string}
     */
    public function transfer(array $input, ?int $userId): array
    {
        $text = fn (string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';
        $values = ['sku' => $text('sku'), 'quantity' => $text('quantity'), 'from' => $text('from'), 'to' => $text('to'), 'comment' => $text('comment')];
        $fail = fn (string $error, string $field, array $params = []) => ['error' => $error, 'params' => $params, 'field' => $field, 'values' => $values, 'sku' => null];

        if (!$this->canTransfer()) {
            return $fail('error_stock_transfer_unsupported', 'sku');
        }

        if ($values['sku'] === '' || mb_strlen($values['sku']) > self::SKU_MAX) {
            return $fail($values['sku'] === '' ? 'error_stock_sku_required' : 'error_stock_sku_unknown', 'sku');
        }

        if (!preg_match('/^\d{1,9}$/', $values['quantity']) || (int) $values['quantity'] < 1) {
            return $fail('error_stock_quantity_invalid', 'quantity', ['max' => 999999999]);
        }

        foreach (['from', 'to'] as $field) {
            if (!preg_match('/^\d{1,18}$/', $values[$field])) {
                return $fail('error_stock_location_unknown', $field);
            }
        }

        if (mb_strlen($values['comment']) > self::COMMENT_MAX) {
            return $fail('error_stock_comment_long', 'comment', ['max' => self::COMMENT_MAX]);
        }

        $variant = $this->findBySku($values['sku']);

        if ($variant === null) {
            return $fail('error_stock_sku_unknown', 'sku');
        }

        try {
            $this->warehouse->transfer($variant['id'], (int) $values['quantity'], (int) $values['from'], (int) $values['to'], $values['comment'] !== '' ? $values['comment'] : null, $userId);
        } catch (StockException $e) {
            return $fail($e->getMessage(), in_array($e->getMessage(), ['error_stock_location_not_enough', 'error_stock_quantity_invalid'], true) ? 'quantity' : 'to', $e->params());
        }

        return ['error' => null, 'params' => [], 'field' => null, 'values' => $values, 'sku' => $variant['sku']];
    }

    /**
     * Stock of every SKU: on hand, reserved, available. $search matches the product name or the SKU.
     *
     * @return array{rows: array<int, array<string, mixed>>, total: int, pages: int, page: int}
     */
    public function levels(string $search, int $page): array
    {
        $pdo = Connection::getInstance();
        $variants = Connection::getQuotedTableName('product_variants');
        $products = Connection::getQuotedTableName('products');
        $items = Connection::getQuotedTableName('stock_items');
        $opts = Connection::getQuotedTableName('variant_option_values');
        $attrs = Connection::getQuotedTableName('attributes');
        $values = Connection::getQuotedTableName('attribute_values');

        $where = '';
        $params = [];

        if ($search !== '') {
            $like = '%' . addcslashes($search, '\\%_') . '%';
            $where = 'WHERE (p.name LIKE ? OR v.sku LIKE ?)';
            $params = [$like, $like];
        }

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$variants} v JOIN {$products} p ON p.id = v.product_id {$where}");
        $stmt->execute($params);
        $total = (int) $stmt->fetchColumn();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);

        $stmt = $pdo->prepare(
            "SELECT v.id, v.sku, v.is_active, p.id AS product_id, p.name,
                    COALESCE(i.on_hand, v.stock) AS on_hand, COALESCE(i.reserved, 0) AS reserved,
                    (SELECT GROUP_CONCAT(CONCAT(a.name, ': ', val.label) ORDER BY o.attribute_id SEPARATOR ', ')
                       FROM {$opts} o JOIN {$attrs} a ON a.id = o.attribute_id
                       JOIN {$values} val ON val.id = o.value_id AND val.attribute_id = o.attribute_id
                      WHERE o.variant_id = v.id) AS options
               FROM {$variants} v
               JOIN {$products} p ON p.id = v.product_id
               LEFT JOIN {$items} i ON i.variant_id = v.id
               {$where}
              ORDER BY p.id DESC, v.sort_order, v.id
              LIMIT " . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE)
        );
        $stmt->execute($params);
        $rows = array_map(function (array $row): array {
            $row['on_hand'] = (int) $row['on_hand'];
            $row['reserved'] = (int) $row['reserved'];
            $row['available'] = max(0, $row['on_hand'] - $row['reserved']);
            $row['split'] = [];

            return $row;
        }, $stmt->fetchAll(\PDO::FETCH_ASSOC));
        $rows = $this->withSplit($rows);

        return ['rows' => $rows, 'total' => $total, 'pages' => $pages, 'page' => $page];
    }

    /**
     * Adds to every row the quantity per location (location id => quantity). A SKU the warehouse has not split yet sits in the default location.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function withSplit(array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }

        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = Connection::getInstance()->prepare('SELECT variant_id, location_id, on_hand FROM ' . Connection::getQuotedTableName('stock_location_items') . " WHERE variant_id IN ({$in}) AND on_hand <> 0");
        $stmt->execute($ids);
        $split = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $item) {
            $split[(int) $item['variant_id']][(int) $item['location_id']] = (int) $item['on_hand'];
        }

        $default = null;

        foreach ($rows as &$row) {
            $row['split'] = $split[(int) $row['id']] ?? [];

            if ($row['split'] === [] && $row['on_hand'] > 0) {
                $default ??= array_values(array_filter($this->locations->all(), static fn (array $l): bool => $l['is_default']))[0]['id'] ?? null;

                if ($default !== null) {
                    $row['split'] = [(int) $default => $row['on_hand']];
                }
            }
        }

        unset($row);

        return $rows;
    }

    /**
     * The journal, newest first. $sku filters one SKU (exact, case-insensitive).
     *
     * @return array{rows: array<int, array<string, mixed>>, total: int, pages: int, page: int}
     */
    public function movements(int $page, int $perPage = self::PER_PAGE, string $sku = ''): array
    {
        $pdo = Connection::getInstance();
        $movements = Connection::getQuotedTableName('stock_movements');
        $users = Connection::getQuotedTableName('users');
        $where = $sku !== '' ? 'WHERE m.sku = ?' : '';
        $params = $sku !== '' ? [$sku] : [];

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$movements} m {$where}");
        $stmt->execute($params);
        $total = (int) $stmt->fetchColumn();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $pages);

        $locations = Connection::getQuotedTableName('stock_locations');
        $stmt = $pdo->prepare(
            "SELECT m.id, m.sku, m.type, m.quantity, m.on_hand_after, m.reserved_after, m.comment, m.reference, m.created_at, u.name AS user_name,
                    l.code AS location_code, l.name AS location_name, l.is_default AS location_default
               FROM {$movements} m LEFT JOIN {$users} u ON u.id = m.user_id LEFT JOIN {$locations} l ON l.id = m.location_id
               {$where}
              ORDER BY m.id DESC
              LIMIT " . (int) $perPage . ' OFFSET ' . (($page - 1) * $perPage)
        );
        $stmt->execute($params);

        return ['rows' => $stmt->fetchAll(\PDO::FETCH_ASSOC), 'total' => $total, 'pages' => $pages, 'page' => $page];
    }

    /** @return array{id: int, sku: string}|null */
    private function findBySku(string $sku): ?array
    {
        $variants = Connection::getQuotedTableName('product_variants');
        $stmt = Connection::getInstance()->prepare("SELECT id, sku FROM {$variants} WHERE sku = ?");
        $stmt->execute([$sku]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : ['id' => (int) $row['id'], 'sku' => (string) $row['sku']];
    }
}
