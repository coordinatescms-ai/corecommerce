<?php

declare(strict_types=1);

namespace App\Inventory;

use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\TransactionManager;

/**
 * The built-in stock driver "local": on-hand quantity per location, reservations per SKU, every change written to the movement journal.
 *
 * available = max(0, on_hand - reserved). stock_items is the TOTAL of a SKU (on_hand = the sum over its locations, reserved);
 * stock_location_items is the split by location. product_variants.stock (and products.stock) are the cache of "available", refreshed here
 * after every change - nothing else writes them. All changes run in a transaction and lock the stock row (SELECT ... FOR UPDATE),
 * so two simultaneous orders cannot sell the same unit.
 *
 * Which location is used when none is named: a receipt goes to the default location; a sale, a write-off and a negative total correction
 * take the goods from the active locations by priority (lower number first), inactive locations last.
 *
 * Movement types and the sign of `quantity` in the journal (one row per location touched; location_id NULL = the total):
 *   receipt    +on_hand   goods received / manual increase
 *   writeoff   -on_hand   loss, damage (only free goods, never the reserved ones)
 *   correction  on_hand set to a counted number; quantity = the difference
 *   reserve    +reserved  an order was placed
 *   release    -reserved  the order was cancelled
 *   sale       -on_hand   the reserved goods were shipped (reserved drops by the same amount)
 *   transfer   -/+        goods moved between two locations (two rows, the total does not change)
 *
 * Every written row is told to the listeners (InventoryEvents::MOVEMENT).
 */
class WarehouseInventory implements InventoryProviderInterface
{
    public const RECEIPT = 'receipt';
    public const WRITEOFF = 'writeoff';
    public const CORRECTION = 'correction';
    public const RESERVE = 'reserve';
    public const RELEASE = 'release';
    public const SALE = 'sale';
    public const TRANSFER = 'transfer';

    private const MAX = 999999999;

    public function driver(): string
    {
        return InventoryDriverRegistry::LOCAL;
    }

    public function capabilities(): array
    {
        return [self::CAP_LOCATIONS, self::CAP_RESERVATIONS, self::CAP_TRANSFERS];
    }

    public function available(int $variantId): int
    {
        $row = $this->row($variantId);

        return $row === null ? 0 : max(0, $row['on_hand'] - $row['reserved']);
    }

    public function onHand(int $variantId): int
    {
        $row = $this->row($variantId);

        return $row === null ? 0 : $row['on_hand'];
    }

    public function reserved(int $variantId): int
    {
        $row = $this->row($variantId);

        return $row === null ? 0 : $row['reserved'];
    }

    public function onHandAt(int $variantId, int $locationId): int
    {
        return $this->distribution($variantId)[$locationId] ?? 0;
    }

    /**
     * On-hand quantity of a SKU per location: location id => quantity (only the locations that hold the SKU).
     * A SKU that was never touched by the warehouse has its cached quantity in the default location.
     *
     * @return array<int, int>
     */
    public function distribution(int $variantId): array
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare('SELECT location_id, on_hand FROM ' . Connection::getQuotedTableName('stock_location_items') . ' WHERE variant_id = ? AND on_hand <> 0');
        $stmt->execute([$variantId]);
        $result = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $result[(int) $row['location_id']] = (int) $row['on_hand'];
        }

        if ($result === []) {
            $total = $this->onHand($variantId);

            if ($total > 0) {
                $default = $this->defaultLocation();
                $result[(int) $default['id']] = $total;
            }
        }

        return $result;
    }

    public function totalForProduct(int $productId): int
    {
        $table = Connection::getQuotedTableName('product_variants');
        $stmt = Connection::getInstance()->prepare("SELECT COALESCE(SUM(stock), 0) FROM {$table} WHERE product_id = ? AND is_active = 1");
        $stmt->execute([$productId]);

        return (int) $stmt->fetchColumn();
    }

    /** The product form: the entered number is the on-hand total. Nothing is logged when it did not change. */
    public function setQuantity(int $variantId, int $quantity): void
    {
        $this->correct($variantId, $quantity, null, null, null, null);
    }

    public function receive(int $variantId, int $quantity, ?string $comment = null, ?int $userId = null, ?string $reference = null, ?int $locationId = null): void
    {
        $this->change($variantId, self::RECEIPT, $quantity, $comment, $userId, $reference, $locationId);
    }

    public function writeOff(int $variantId, int $quantity, ?string $comment = null, ?int $userId = null, ?string $reference = null, ?int $locationId = null): void
    {
        $this->change($variantId, self::WRITEOFF, $quantity, $comment, $userId, $reference, $locationId);
    }

    /** Sets the counted quantity (of the location, or of the total; may be below the reserved one: the goods are really gone). */
    public function correct(int $variantId, int $quantity, ?string $comment = null, ?int $userId = null, ?string $reference = null, ?int $locationId = null): void
    {
        $this->change($variantId, self::CORRECTION, $quantity, $comment, $userId, $reference, $locationId);
    }

    public function reserve(int $variantId, int $quantity, ?string $comment = null, ?int $userId = null, ?string $reference = null): void
    {
        $this->change($variantId, self::RESERVE, $quantity, $comment, $userId, $reference, null);
    }

    public function release(int $variantId, int $quantity, ?string $comment = null, ?int $userId = null, ?string $reference = null): void
    {
        $this->change($variantId, self::RELEASE, $quantity, $comment, $userId, $reference, null);
    }

    public function sell(int $variantId, int $quantity, ?string $comment = null, ?int $userId = null, ?string $reference = null, ?int $locationId = null): void
    {
        $this->change($variantId, self::SALE, $quantity, $comment, $userId, $reference, $locationId);
    }

    public function transfer(int $variantId, int $quantity, int $fromLocationId, int $toLocationId, ?string $comment = null, ?int $userId = null, ?string $reference = null): void
    {
        if ($quantity < 1 || $quantity > self::MAX) {
            throw new StockException('error_stock_quantity_invalid', ['max' => self::MAX]);
        }

        if ($fromLocationId === $toLocationId) {
            throw new StockException('error_stock_transfer_same');
        }

        $comment = $this->cleanComment($comment);

        TransactionManager::transaction(function () use ($variantId, $quantity, $fromLocationId, $toLocationId, $comment, $userId, $reference) {
            $state = $this->lock($variantId);
            $from = $this->location($fromLocationId);
            $to = $this->location($toLocationId);

            if ($from === null || $to === null) {
                throw new StockException('error_stock_location_unknown');
            }

            if (!$to['is_active']) {
                throw new StockException('error_stock_location_inactive');
            }

            $have = $state['levels'][$fromLocationId] ?? 0;

            if ($quantity > $have) {
                throw new StockException('error_stock_location_not_enough', ['available' => $have]);
            }

            $this->applyLevel($variantId, $state['levels'], $fromLocationId, -$quantity);
            $this->applyLevel($variantId, $state['levels'], $toLocationId, $quantity);

            $events = [
                $this->journal($state, self::TRANSFER, -$quantity, $from, $state['on_hand'], $state['reserved'], $comment, $userId, $reference),
                $this->journal($state, self::TRANSFER, $quantity, $to, $state['on_hand'], $state['reserved'], $comment, $userId, $reference),
            ];

            $this->finish($variantId, $state, $state['on_hand'], $state['reserved'], $events);
        });
    }

    /**
     * One operation under a row lock. $quantity is a positive amount (for a correction: the counted quantity).
     *
     * @throws StockException
     */
    private function change(int $variantId, string $type, int $quantity, ?string $comment, ?int $userId, ?string $reference, ?int $locationId): void
    {
        if ($quantity < 0 || $quantity > self::MAX || ($quantity === 0 && $type !== self::CORRECTION)) {
            throw new StockException('error_stock_quantity_invalid', ['max' => self::MAX]);
        }

        $comment = $this->cleanComment($comment);

        TransactionManager::transaction(function () use ($variantId, $type, $quantity, $comment, $userId, $reference, $locationId) {
            $state = $this->lock($variantId);
            $onHand = $state['on_hand'];
            $reserved = $state['reserved'];
            $free = max(0, $onHand - $reserved);
            $target = $locationId !== null ? $this->location($locationId) : null;

            if ($locationId !== null && $target === null && !in_array($type, [self::RESERVE, self::RELEASE], true)) {
                throw new StockException('error_stock_location_unknown');
            }

            // [location row or null, signed change of the quantity there, change of on_hand, change of reserved]
            $parts = [];

            switch ($type) {
                case self::RECEIPT:
                    $place = $target ?? $this->defaultLocation();

                    if (!$place['is_active']) {
                        throw new StockException('error_stock_location_inactive');
                    }

                    $parts[] = [$place, $quantity, $quantity, 0];
                    break;
                case self::WRITEOFF:
                    if ($quantity > $free) {
                        throw new StockException('error_stock_not_enough', ['available' => $free]);
                    }

                    foreach ($this->take($state, $quantity, $target) as [$place, $amount]) {
                        $parts[] = [$place, -$amount, -$amount, 0];
                    }
                    break;
                case self::CORRECTION:
                    if ($target !== null) {
                        $delta = $quantity - ($state['levels'][(int) $target['id']] ?? 0);
                        $parts[] = [$target, $delta, $delta, 0];
                    } else {
                        $delta = $quantity - $onHand;

                        if ($delta > 0) {
                            $parts[] = [$this->defaultLocation(), $delta, $delta, 0];
                        } elseif ($delta < 0) {
                            foreach ($this->take($state, -$delta, null) as [$place, $amount]) {
                                $parts[] = [$place, -$amount, -$amount, 0];
                            }
                        }
                    }

                    if (array_sum(array_column($parts, 1)) === 0) {
                        return;
                    }
                    break;
                case self::RESERVE:
                    if ($quantity > $free) {
                        throw new StockException('error_stock_not_enough', ['available' => $free]);
                    }

                    $parts[] = [null, $quantity, 0, $quantity];
                    break;
                case self::RELEASE:
                    if ($quantity > $reserved) {
                        throw new StockException('error_stock_release_too_much', ['reserved' => $reserved]);
                    }

                    $parts[] = [null, -$quantity, 0, -$quantity];
                    break;
                case self::SALE:
                    if ($quantity > $reserved || $quantity > $onHand) {
                        throw new StockException('error_stock_release_too_much', ['reserved' => $reserved]);
                    }

                    foreach ($this->take($state, $quantity, $target) as [$place, $amount]) {
                        $parts[] = [$place, -$amount, -$amount, -$amount];
                    }
                    break;
                default:
                    throw new StockException('error_stock_type_invalid');
            }

            $events = [];
            $runOn = $onHand;
            $runReserved = $reserved;

            foreach ($parts as [$place, $delta, $onDelta, $reservedDelta]) {
                if ($place !== null) {
                    $this->applyLevel($variantId, $state['levels'], (int) $place['id'], $delta);
                }

                $runOn += $onDelta;
                $runReserved += $reservedDelta;

                if ($runOn > self::MAX) {
                    throw new StockException('error_stock_quantity_invalid', ['max' => self::MAX]);
                }

                $events[] = $this->journal($state, $type, $delta, $place, $runOn, $runReserved, $comment, $userId, $reference);
            }

            $this->finish($variantId, $state, $runOn, $runReserved, $events);
        });
    }

    /**
     * Reads the stock row under a lock and makes the split by location agree with the total (a SKU that was never split, or an old
     * difference, is put right in the default location).
     *
     * @return array{variant_id: int, sku: string, product_id: int, on_hand: int, reserved: int, levels: array<int, int>, order: list<int>}
     */
    private function lock(int $variantId): array
    {
        $pdo = Connection::getInstance();
        $items = Connection::getQuotedTableName('stock_items');
        $variants = Connection::getQuotedTableName('product_variants');
        $stmt = $pdo->prepare("SELECT sku, product_id, stock FROM {$variants} WHERE id = ?");
        $stmt->execute([$variantId]);
        $variant = $stmt->fetch(\PDO::FETCH_ASSOC);

        if ($variant === false) {
            throw new StockException('error_stock_sku_unknown');
        }

        // The row is created from the cached quantity the first time (SKUs that existed before the warehouse).
        $pdo->prepare("INSERT IGNORE INTO {$items} (variant_id, on_hand, reserved) VALUES (?, ?, 0)")->execute([$variantId, (int) $variant['stock']]);
        $stmt = $pdo->prepare("SELECT on_hand, reserved FROM {$items} WHERE variant_id = ? FOR UPDATE");
        $stmt->execute([$variantId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        $state = [
            'variant_id' => $variantId,
            'sku' => (string) $variant['sku'],
            'product_id' => (int) $variant['product_id'],
            'on_hand' => (int) $row['on_hand'],
            'reserved' => (int) $row['reserved'],
            'levels' => [],
            'order' => [],
        ];

        $this->loadLevels($state);
        $difference = $state['on_hand'] - array_sum($state['levels']);

        if ($difference !== 0) {
            $default = $this->defaultLocation();
            $id = (int) $default['id'];
            $this->applyLevel($variantId, $state['levels'], $id, max($difference, -($state['levels'][$id] ?? 0)));
            $this->loadLevels($state);
        }

        return $state;
    }

    /** @param array<string, mixed> $state */
    private function loadLevels(array &$state): void
    {
        $locations = Connection::getQuotedTableName('stock_locations');
        $stmt = Connection::getInstance()->prepare(
            'SELECT li.location_id, li.on_hand FROM ' . Connection::getQuotedTableName('stock_location_items') . " li
               JOIN {$locations} l ON l.id = li.location_id
              WHERE li.variant_id = ? AND li.on_hand > 0
              ORDER BY l.is_active DESC, l.priority ASC, l.is_default DESC, l.id ASC FOR UPDATE"
        );
        $stmt->execute([$state['variant_id']]);
        $state['levels'] = [];
        $state['order'] = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $state['levels'][(int) $row['location_id']] = (int) $row['on_hand'];
            $state['order'][] = (int) $row['location_id'];
        }
    }

    /**
     * Takes $quantity from the named location, or by priority from all.
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed>|null $target
     * @return list<array{0: array<string, mixed>, 1: int}> location row and the amount taken from it
     */
    private function take(array $state, int $quantity, ?array $target): array
    {
        if ($target !== null) {
            $have = $state['levels'][(int) $target['id']] ?? 0;

            if ($quantity > $have) {
                throw new StockException('error_stock_location_not_enough', ['available' => $have]);
            }

            return [[$target, $quantity]];
        }

        $taken = [];
        $left = $quantity;

        foreach ($state['order'] as $id) {
            if ($left === 0) {
                break;
            }

            $amount = min($left, $state['levels'][$id]);
            $place = $this->location($id);

            if ($amount > 0 && $place !== null) {
                $taken[] = [$place, $amount];
                $left -= $amount;
            }
        }

        if ($left > 0) {
            throw new StockException('error_stock_not_enough', ['available' => $quantity - $left]);
        }

        return $taken;
    }

    /** @param array<int, int> $levels changed in place */
    private function applyLevel(int $variantId, array &$levels, int $locationId, int $delta): void
    {
        $table = Connection::getQuotedTableName('stock_location_items');
        $pdo = Connection::getInstance();
        $new = ($levels[$locationId] ?? 0) + $delta;
        $stmt = $pdo->prepare("SELECT on_hand FROM {$table} WHERE location_id = ? AND variant_id = ?");
        $stmt->execute([$locationId, $variantId]);

        if ($stmt->fetchColumn() === false) {
            $pdo->prepare("INSERT INTO {$table} (location_id, variant_id, on_hand) VALUES (?, ?, ?)")->execute([$locationId, $variantId, $new]);
        } else {
            $pdo->prepare("UPDATE {$table} SET on_hand = ? WHERE location_id = ? AND variant_id = ?")->execute([$new, $locationId, $variantId]);
        }

        $levels[$locationId] = $new;
    }

    /**
     * Writes one journal row and returns it as the event payload.
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed>|null $place
     * @return array<string, mixed>
     */
    private function journal(array $state, string $type, int $delta, ?array $place, int $onHandAfter, int $reservedAfter, ?string $comment, ?int $userId, ?string $reference): array
    {
        $reference = $reference !== null ? mb_substr($reference, 0, 64) : null;
        $pdo = Connection::getInstance();
        $pdo->prepare('INSERT INTO ' . Connection::getQuotedTableName('stock_movements') . ' (variant_id, sku, type, location_id, quantity, on_hand_after, reserved_after, comment, reference, user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$state['variant_id'], $state['sku'], $type, $place !== null ? (int) $place['id'] : null, $delta, $onHandAfter, $reservedAfter, $comment, $reference, $userId]);

        return [
            'id' => (int) $pdo->lastInsertId(),
            'variant_id' => $state['variant_id'],
            'sku' => $state['sku'],
            'type' => $type,
            'quantity' => $delta,
            'location_id' => $place !== null ? (int) $place['id'] : null,
            'location_code' => $place !== null ? (string) $place['code'] : null,
            'on_hand_after' => $onHandAfter,
            'reserved_after' => $reservedAfter,
            'comment' => $comment,
            'reference' => $reference,
            'user_id' => $userId,
        ];
    }

    /**
     * The totals, the cache of "available", then the events (still inside the transaction: see InventoryEvents).
     *
     * @param array<string, mixed> $state
     * @param list<array<string, mixed>> $events
     */
    private function finish(int $variantId, array $state, int $onHand, int $reserved, array $events): void
    {
        Connection::getInstance()->prepare('UPDATE ' . Connection::getQuotedTableName('stock_items') . ' SET on_hand = ?, reserved = ? WHERE variant_id = ?')
            ->execute([$onHand, $reserved, $variantId]);
        StockCache::refresh($variantId, max(0, $onHand - $reserved));

        foreach ($events as $event) {
            InventoryEvents::movement($event);
        }
    }

    private function cleanComment(?string $comment): ?string
    {
        return $comment !== null && trim($comment) !== '' ? mb_substr(trim($comment), 0, 255) : null;
    }

    /** @return array{id: int, code: string, is_active: bool, is_default: bool}|null */
    private function location(int $id): ?array
    {
        $stmt = Connection::getInstance()->prepare('SELECT id, code, is_active, is_default FROM ' . Connection::getQuotedTableName('stock_locations') . ' WHERE id = ?');
        $stmt->execute([$id]);

        return $this->locationRow($stmt->fetch(\PDO::FETCH_ASSOC));
    }

    /** The default location; it is created when it is missing (a database that was edited by hand). */
    private function defaultLocation(): array
    {
        $pdo = Connection::getInstance();
        $table = Connection::getQuotedTableName('stock_locations');
        $row = $pdo->query("SELECT id, code, is_active, is_default FROM {$table} WHERE is_default = 1 ORDER BY id LIMIT 1")->fetch(\PDO::FETCH_ASSOC);

        if ($row === false) {
            $pdo->exec("INSERT IGNORE INTO {$table} (code, name, is_default, is_active, priority) VALUES ('main', '', 1, 1, 0)");
            $pdo->exec("UPDATE {$table} SET is_default = 1 WHERE code = 'main'");
            $row = $pdo->query("SELECT id, code, is_active, is_default FROM {$table} WHERE is_default = 1 ORDER BY id LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
        }

        return $this->locationRow($row);
    }

    /** @return array{id: int, code: string, is_active: bool, is_default: bool}|null */
    private function locationRow(mixed $row): ?array
    {
        return !is_array($row) ? null : ['id' => (int) $row['id'], 'code' => (string) $row['code'], 'is_active' => (bool) $row['is_active'], 'is_default' => (bool) $row['is_default']];
    }

    /** @return array{on_hand: int, reserved: int}|null null when the SKU does not exist */
    private function row(int $variantId): ?array
    {
        $items = Connection::getQuotedTableName('stock_items');
        $variants = Connection::getQuotedTableName('product_variants');
        $stmt = Connection::getInstance()->prepare(
            "SELECT COALESCE(i.on_hand, v.stock) AS on_hand, COALESCE(i.reserved, 0) AS reserved
               FROM {$variants} v LEFT JOIN {$items} i ON i.variant_id = v.id WHERE v.id = ?"
        );
        $stmt->execute([$variantId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : ['on_hand' => (int) $row['on_hand'], 'reserved' => (int) $row['reserved']];
    }
}
