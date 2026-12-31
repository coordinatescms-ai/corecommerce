<?php

namespace App\PriceBulk;

use App\Support\Money;
use App\Support\Queue\DatabaseQueue;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\TransactionManager;

/**
 * Bulk price change: preview, run (at once up to ASYNC_THRESHOLD products, otherwise in the background queue),
 * the log with a snapshot of every changed product, and the rollback.
 *
 * Prices are changed where they are entered - products.base_price / base_old_price (what the product form shows) -
 * and then the SKUs (base +- the adjustment of their options) and the cached products.price / old_price
 * (the cheapest active SKU) are rebuilt, exactly as VariantService does it when a product is saved.
 */
class PriceBulkService
{
    public const JOB_APPLY = 'price_bulk.apply';
    public const JOB_ROLLBACK = 'price_bulk.rollback';

    /** More matching products than this: the work is done by the queue, not inside the request. */
    public const ASYNC_THRESHOLD = 100;
    public const CHUNK = 200;
    /** A background job stops after this many seconds and hands the rest to a new job. */
    public const JOB_BUDGET = 25.0;

    public const STATE_APPLIED = 0;
    public const STATE_ROLLED_BACK = 1;
    public const STATE_SKIPPED = 2;

    private const ACTIVE = ['queued', 'running', 'rolling_back'];

    public function __construct(private DatabaseQueue $queue)
    {
    }

    // ---------------------------------------------------------------- preview

    /**
     * @return array{matched: int, async: bool, sample: array<int,array{name: string, price: string, new_price: string, old_price: ?string, new_old_price: ?string}>}
     */
    public function preview(PriceChange $change): array
    {
        $pdo = Connection::getInstance();
        $products = Connection::getQuotedTableName('products');
        [$where, $bind] = $this->scope($change);

        $count = $pdo->prepare("SELECT COUNT(*) FROM {$products} p WHERE {$where}");
        $count->execute($bind);
        $matched = (int) $count->fetchColumn();

        $stmt = $pdo->prepare("SELECT p.id, p.name, p.base_price, p.base_old_price FROM {$products} p WHERE {$where} ORDER BY p.id LIMIT 5");
        $stmt->execute($bind);
        $sample = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $price = Money::cents((string) $row['base_price']);
            $old = $row['base_old_price'] !== null ? Money::cents((string) $row['base_old_price']) : null;
            [$newPrice, $newOld] = PriceCalculator::calculate($change, $price, $old);

            $sample[] = [
                'name' => (string) $row['name'],
                'price' => Money::format($price),
                'new_price' => Money::format($newPrice),
                'old_price' => $old !== null ? Money::format($old) : null,
                'new_old_price' => $newOld !== null ? Money::format($newOld) : null,
            ];
        }

        return ['matched' => $matched, 'async' => $matched > self::ASYNC_THRESHOLD, 'sample' => $sample];
    }

    // ---------------------------------------------------------------- run

    /**
     * Creates the log entry and starts the work. A small selection is finished before the method returns.
     *
     * @return array{ok: bool, error: ?string, batch: ?array<string,mixed>, async: bool}
     */
    public function start(PriceChange $change, ?int $userId, ?string $userEmail): array
    {
        if ($this->activeBatch() !== null) {
            return ['ok' => false, 'error' => 'price_bulk_error_busy', 'batch' => null, 'async' => false];
        }

        $matched = $this->preview($change)['matched'];

        if ($matched === 0) {
            return ['ok' => false, 'error' => 'price_bulk_error_nothing', 'batch' => null, 'async' => false];
        }

        $pdo = Connection::getInstance();
        $batches = Connection::getQuotedTableName('price_change_batches');
        $pdo->prepare("INSERT INTO {$batches} (user_id, user_email, status, params, total_products) VALUES (?, ?, 'queued', ?, ?)")
            ->execute([$userId, $userEmail, json_encode($change->toArray(), JSON_THROW_ON_ERROR), $matched]);
        $id = (int) $pdo->lastInsertId();
        $async = $matched > self::ASYNC_THRESHOLD;

        if ($async) {
            $this->queue->push(self::JOB_APPLY, ['batch' => $id]);
        } else {
            try {
                $this->process($id, PHP_FLOAT_MAX);
            } catch (\Throwable $e) {
                $this->markFailed($id, $e->getMessage());
                error_log('Bulk price change #' . $id . ' failed: ' . $e->getMessage());

                return ['ok' => false, 'error' => 'price_bulk_error_failed', 'batch' => $this->status($id), 'async' => false];
            }
        }

        return ['ok' => true, 'error' => null, 'batch' => $this->status($id), 'async' => $async];
    }

    /**
     * Applies the operation to the next products of the batch until it is finished or the time is up.
     * Safe to call again: the position is kept in the batch, a product already logged is never changed twice.
     *
     * @return bool true when the batch is finished
     */
    public function process(int $batchId, float $seconds): bool
    {
        $batch = $this->row($batchId);

        if ($batch === null || !in_array($batch['status'], ['queued', 'running'], true)) {
            return true;
        }

        $change = PriceChange::fromArray((array) json_decode((string) $batch['params'], true));
        $deadline = microtime(true) + $seconds;
        $pdo = Connection::getInstance();
        $batches = Connection::getQuotedTableName('price_change_batches');
        $pdo->prepare("UPDATE {$batches} SET status = 'running', started_at = COALESCE(started_at, NOW()) WHERE id = ?")->execute([$batchId]);

        do {
            $last = (int) $pdo->query("SELECT last_product_id FROM {$batches} WHERE id = " . $batchId)->fetchColumn();
            $ids = $this->nextIds($change, $last);

            if ($ids === []) {
                $pdo->prepare("UPDATE {$batches} SET status = 'done', finished_at = NOW() WHERE id = ?")->execute([$batchId]);

                return true;
            }

            TransactionManager::transaction(fn () => $this->applyChunk($batchId, $change, $ids));
        } while (microtime(true) < $deadline);

        return false;
    }

    /** Called by the queue when the job has failed for good: what was changed stays logged and can be rolled back. */
    public function markFailed(int $batchId, string $message): void
    {
        $batches = Connection::getQuotedTableName('price_change_batches');
        Connection::getInstance()->prepare("UPDATE {$batches} SET status = 'failed', error = ?, finished_at = NOW() WHERE id = ? AND status IN ('queued', 'running', 'rolling_back')")
            ->execute([mb_substr($message, 0, 500), $batchId]);
    }

    /** @param int[] $ids */
    private function applyChunk(int $batchId, PriceChange $change, array $ids): void
    {
        $pdo = Connection::getInstance();
        $products = Connection::getQuotedTableName('products');
        $variants = Connection::getQuotedTableName('product_variants');
        $options = Connection::getQuotedTableName('product_option_values');
        $optionRows = Connection::getQuotedTableName('variant_option_values');
        $items = Connection::getQuotedTableName('price_change_items');
        $batches = Connection::getQuotedTableName('price_change_batches');
        $in = implode(',', array_fill(0, count($ids), '?'));

        $stmt = $pdo->prepare("SELECT id, base_price, base_old_price, price, old_price FROM {$products} WHERE id IN ({$in}) FOR UPDATE");
        $stmt->execute($ids);
        $rows = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $rows[(int) $row['id']] = $row;
        }

        // SKUs of the products with the adjustment of their options (SKU price = base price + adjustment, as VariantService builds it).
        $stmt = $pdo->prepare(
            "SELECT v.id, v.product_id, v.price, v.old_price, v.is_active,
                    COALESCE((SELECT SUM(pov.price_delta) FROM {$optionRows} vov
                               JOIN {$options} pov ON pov.product_id = vov.product_id AND pov.attribute_id = vov.attribute_id AND pov.value_id = vov.value_id
                              WHERE vov.variant_id = v.id), 0) AS adjustment
               FROM {$variants} v WHERE v.product_id IN ({$in}) ORDER BY v.id FOR UPDATE"
        );
        $stmt->execute($ids);
        $skus = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $skus[(int) $row['product_id']][] = $row;
        }

        $insert = $pdo->prepare("INSERT IGNORE INTO {$items} (batch_id, product_id, snapshot, after_price, after_old_price) VALUES (?, ?, ?, ?, ?)");
        $setVariant = $pdo->prepare("UPDATE {$variants} SET price = ?, old_price = ? WHERE id = ?");
        $setProduct = $pdo->prepare("UPDATE {$products} SET base_price = ?, base_old_price = ?, price = ?, old_price = ? WHERE id = ?");
        $changed = 0;
        $skipped = 0;

        foreach ($ids as $id) {
            $row = $rows[$id] ?? null;

            if ($row === null) {
                $skipped++;
                continue;
            }

            $price = Money::cents((string) $row['base_price']);
            $old = $row['base_old_price'] !== null ? Money::cents((string) $row['base_old_price']) : null;
            [$newPrice, $newOld] = PriceCalculator::calculate($change, $price, $old);

            if ($newPrice === $price && $newOld === $old) {
                $skipped++;
                continue;
            }

            $snapshot = [
                'base_price' => (string) $row['base_price'], 'base_old_price' => $row['base_old_price'],
                'price' => (string) $row['price'], 'old_price' => $row['old_price'],
                'variants' => array_map(fn (array $v) => ['id' => (int) $v['id'], 'price' => (string) $v['price'], 'old_price' => $v['old_price']], $skus[$id] ?? []),
            ];
            $insert->execute([$batchId, $id, json_encode($snapshot, JSON_THROW_ON_ERROR), Money::format($newPrice), $newOld !== null ? Money::format($newOld) : null]);

            if ($insert->rowCount() === 0) {
                continue; // this product of this batch is already logged (the chunk was repeated)
            }

            // SKUs: the new base +- their own adjustment; the aggregate is the cheapest active SKU (VariantService::refreshAggregates).
            $cheapest = null;

            foreach ($skus[$id] ?? [] as $sku) {
                $delta = (int) round(((float) $sku['adjustment']) * 100);
                $skuPrice = max($newPrice + $delta, PriceCalculator::MIN_PRICE);
                $skuOld = $newOld !== null ? max($newOld + $delta, PriceCalculator::MIN_PRICE) : null;
                $setVariant->execute([Money::format($skuPrice), $skuOld !== null ? Money::format($skuOld) : null, $sku['id']]);

                if ((int) $sku['is_active'] === 1 && ($cheapest === null || $skuPrice < $cheapest[0])) {
                    $cheapest = [$skuPrice, $skuOld];
                }
            }

            [$shownPrice, $shownOld] = $cheapest ?? [$newPrice, $newOld];
            $setProduct->execute([Money::format($newPrice), $newOld !== null ? Money::format($newOld) : null, Money::format($shownPrice), $shownOld !== null ? Money::format($shownOld) : null, $id]);
            $changed++;
        }

        $pdo->prepare("UPDATE {$batches} SET last_product_id = ?, processed_products = processed_products + ?, changed_products = changed_products + ?, skipped_products = skipped_products + ? WHERE id = ?")
            ->execute([max($ids), count($ids), $changed, $skipped, $batchId]);
    }

    // ---------------------------------------------------------------- rollback

    /**
     * Starts the rollback of a finished (or failed) operation.
     *
     * @return array{ok: bool, error: ?string, batch: ?array<string,mixed>, async: bool}
     */
    public function startRollback(int $batchId): array
    {
        $batch = $this->row($batchId);

        if ($batch === null) {
            return ['ok' => false, 'error' => 'price_bulk_error_unknown', 'batch' => null, 'async' => false];
        }

        if (!in_array($batch['status'], ['done', 'failed'], true) || (int) $batch['changed_products'] === 0) {
            return ['ok' => false, 'error' => 'price_bulk_error_not_rollbackable', 'batch' => null, 'async' => false];
        }

        if ($this->activeBatch() !== null) {
            return ['ok' => false, 'error' => 'price_bulk_error_busy', 'batch' => null, 'async' => false];
        }

        $pdo = Connection::getInstance();
        $batches = Connection::getQuotedTableName('price_change_batches');
        $pdo->prepare("UPDATE {$batches} SET status = 'rolling_back', rollback_cursor = 0, rollback_restored = 0, rollback_skipped = 0, error = NULL WHERE id = ?")->execute([$batchId]);
        $async = (int) $batch['changed_products'] > self::ASYNC_THRESHOLD;

        if ($async) {
            $this->queue->push(self::JOB_ROLLBACK, ['batch' => $batchId]);
        } else {
            try {
                $this->processRollback($batchId, PHP_FLOAT_MAX);
            } catch (\Throwable $e) {
                $this->markFailed($batchId, $e->getMessage());
                error_log('Rollback of bulk price change #' . $batchId . ' failed: ' . $e->getMessage());

                return ['ok' => false, 'error' => 'price_bulk_error_failed', 'batch' => $this->status($batchId), 'async' => false];
            }
        }

        return ['ok' => true, 'error' => null, 'batch' => $this->status($batchId), 'async' => $async];
    }

    /**
     * Restores the logged products. A product whose prices were changed again after the operation is not touched
     * (it would overwrite the newer prices) and is counted as skipped.
     *
     * @return bool true when the rollback is finished
     */
    public function processRollback(int $batchId, float $seconds): bool
    {
        $batch = $this->row($batchId);

        if ($batch === null || $batch['status'] !== 'rolling_back') {
            return true;
        }

        $deadline = microtime(true) + $seconds;
        $pdo = Connection::getInstance();
        $batches = Connection::getQuotedTableName('price_change_batches');
        $items = Connection::getQuotedTableName('price_change_items');

        do {
            $cursor = (int) $pdo->query("SELECT rollback_cursor FROM {$batches} WHERE id = " . $batchId)->fetchColumn();
            $stmt = $pdo->prepare("SELECT id, product_id, snapshot, after_price, after_old_price FROM {$items} WHERE batch_id = ? AND state = 0 AND id > ? ORDER BY id LIMIT " . self::CHUNK);
            $stmt->execute([$batchId, $cursor]);
            $chunk = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            if ($chunk === []) {
                $pdo->prepare("UPDATE {$batches} SET status = 'rolled_back', rolled_back_at = NOW(), finished_at = NOW() WHERE id = ?")->execute([$batchId]);

                return true;
            }

            TransactionManager::transaction(fn () => $this->restoreChunk($batchId, $chunk));
        } while (microtime(true) < $deadline);

        return false;
    }

    /** @param array<int,array<string,mixed>> $chunk */
    private function restoreChunk(int $batchId, array $chunk): void
    {
        $pdo = Connection::getInstance();
        $products = Connection::getQuotedTableName('products');
        $variants = Connection::getQuotedTableName('product_variants');
        $items = Connection::getQuotedTableName('price_change_items');
        $batches = Connection::getQuotedTableName('price_change_batches');
        $restored = 0;
        $skipped = 0;
        $setState = $pdo->prepare("UPDATE {$items} SET state = ? WHERE id = ?");

        foreach ($chunk as $item) {
            $stmt = $pdo->prepare("SELECT base_price, base_old_price FROM {$products} WHERE id = ? FOR UPDATE");
            $stmt->execute([$item['product_id']]);
            $current = $stmt->fetch(\PDO::FETCH_ASSOC);
            $snapshot = json_decode((string) $item['snapshot'], true);

            $untouched = $current !== false && is_array($snapshot)
                && Money::cents((string) $current['base_price']) === Money::cents((string) $item['after_price'])
                && ($current['base_old_price'] === null ? null : Money::cents((string) $current['base_old_price'])) === ($item['after_old_price'] === null ? null : Money::cents((string) $item['after_old_price']));

            if (!$untouched) {
                $setState->execute([self::STATE_SKIPPED, $item['id']]);
                $skipped++;
                continue;
            }

            foreach ($snapshot['variants'] as $variant) {
                $pdo->prepare("UPDATE {$variants} SET price = ?, old_price = ? WHERE id = ? AND product_id = ?")
                    ->execute([$variant['price'], $variant['old_price'], $variant['id'], $item['product_id']]);
            }

            $pdo->prepare("UPDATE {$products} SET base_price = ?, base_old_price = ?, price = ?, old_price = ? WHERE id = ?")
                ->execute([$snapshot['base_price'], $snapshot['base_old_price'], $snapshot['price'], $snapshot['old_price'], $item['product_id']]);
            $setState->execute([self::STATE_ROLLED_BACK, $item['id']]);
            $restored++;
        }

        $pdo->prepare("UPDATE {$batches} SET rollback_cursor = ?, rollback_restored = rollback_restored + ?, rollback_skipped = rollback_skipped + ? WHERE id = ?")
            ->execute([(int) end($chunk)['id'], $restored, $skipped, $batchId]);
    }

    // ---------------------------------------------------------------- log

    /** @return array<string,mixed>|null */
    public function status(int $batchId): ?array
    {
        $row = $this->row($batchId);

        return $row === null ? null : $this->present($row);
    }

    /** @return array<int,array<string,mixed>> the latest operations, newest first */
    public function history(int $limit = 10): array
    {
        $batches = Connection::getQuotedTableName('price_change_batches');
        $rows = Connection::getInstance()->query("SELECT * FROM {$batches} ORDER BY id DESC LIMIT " . max(1, min($limit, 50)))->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(fn (array $row) => $this->present($row), $rows);
    }

    /** The operation that is being carried out now (a second one must wait for it). */
    public function activeBatch(): ?int
    {
        $batches = Connection::getQuotedTableName('price_change_batches');
        // An operation that has not moved for an hour (its worker is gone) does not block the next one.
        Connection::getInstance()->exec("UPDATE {$batches} SET status = 'failed', error = 'timeout', finished_at = NOW() WHERE status IN ('" . implode("','", self::ACTIVE) . "') AND updated_at < DATE_SUB(NOW(), INTERVAL 1 HOUR)");
        $id = Connection::getInstance()->query("SELECT id FROM {$batches} WHERE status IN ('" . implode("','", self::ACTIVE) . "') ORDER BY id DESC LIMIT 1")->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** @return array<string,mixed> */
    private function present(array $row): array
    {
        $params = (array) json_decode((string) $row['params'], true);
        $status = (string) $row['status'];

        return [
            'id' => (int) $row['id'],
            'status' => $status,
            'active' => in_array($status, self::ACTIVE, true),
            'rollbackable' => in_array($status, ['done', 'failed'], true) && (int) $row['changed_products'] > 0,
            'user' => $row['user_email'],
            'created_at' => (string) $row['created_at'],
            'finished_at' => $row['finished_at'],
            'total' => (int) $row['total_products'],
            'processed' => (int) $row['processed_products'],
            'changed' => (int) $row['changed_products'],
            'skipped' => (int) $row['skipped_products'],
            'restored' => (int) $row['rollback_restored'],
            'restore_skipped' => (int) $row['rollback_skipped'],
            'error' => $row['error'],
            'direction' => (string) ($params['direction'] ?? ''),
            'unit' => (string) ($params['unit'] ?? ''),
            'value' => Money::format((int) ($params['value'] ?? 0)),
            'promo' => (bool) ($params['promo'] ?? false),
            'all' => (bool) ($params['all'] ?? false),
            'categories' => count((array) ($params['categories'] ?? [])),
            'brands' => count((array) ($params['brands'] ?? [])),
        ];
    }

    /** @return array<string,mixed>|null */
    private function row(int $batchId): ?array
    {
        $batches = Connection::getQuotedTableName('price_change_batches');
        $stmt = Connection::getInstance()->prepare("SELECT * FROM {$batches} WHERE id = ?");
        $stmt->execute([$batchId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    // ---------------------------------------------------------------- selection

    /** @return int[] the next product ids of the selection after $afterId */
    private function nextIds(PriceChange $change, int $afterId): array
    {
        $products = Connection::getQuotedTableName('products');
        [$where, $bind] = $this->scope($change);
        $stmt = Connection::getInstance()->prepare("SELECT p.id FROM {$products} p WHERE {$where} AND p.id > ? ORDER BY p.id LIMIT " . self::CHUNK);
        $stmt->execute([...$bind, $afterId]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * The conditions of the selection: categories AND brands (all products when nothing is chosen).
     *
     * @return array{0: string, 1: array<int,int>}
     */
    private function scope(PriceChange $change): array
    {
        $where = ['1 = 1'];
        $bind = [];

        if (!$change->allProducts) {
            if ($change->categoryIds !== []) {
                [$inCategory, $ids] = \App\Catalog\ProductCategories::condition($change->categoryIds);
                $where[] = $inCategory;
                $bind = [...$bind, ...$ids];
            }

            if ($change->brandIds !== []) {
                $where[] = 'p.brand_id IN (' . implode(',', array_fill(0, count($change->brandIds), '?')) . ')';
                $bind = [...$bind, ...$change->brandIds];
            }
        }

        return [implode(' AND ', $where), $bind];
    }
}
