<?php

namespace App\Orders;

use App\Inventory\StockLock;
use App\Inventory\InventoryProviderInterface;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\TransactionManager;

/**
 * Moves an order from one status to another together with its goods (reserved -> sold sells, reserved -> free releases,
 * sold -> free receives back). The one place that knows this rule: the order form of the admin panel and the delivery tracking both use it.
 */
class OrderStatusMover
{
    public function __construct(private InventoryProviderInterface $inventory)
    {
    }

    /** Call inside a transaction that holds the lock of the order row. @param array<int,array{variant_id:int,quantity:int}> $items */
    public function move(int $orderId, string $from, string $to, array $items, ?int $actorId): void
    {
        $pdo = Connection::getInstance();
        $orders = Connection::getQuotedTableName('orders');
        [$before, $after] = [OrderStatus::stock($from), OrderStatus::stock($to)];
        $reference = 'order:' . $orderId;
        $comment = 'order #' . $orderId . ' ' . $to;

        foreach ($items as $item) {
            if ($before === 'reserved' && $after === 'sold') {
                $this->inventory->sell($item['variant_id'], $item['quantity'], $comment, $actorId, $reference);
            } elseif ($before === 'reserved' && $after === 'free') {
                $this->inventory->release($item['variant_id'], $item['quantity'], $comment, $actorId, $reference);
            } elseif ($before === 'sold' && $after === 'free') {
                $this->inventory->receive($item['variant_id'], $item['quantity'], $comment, $actorId, $reference);
            }
        }

        $pdo->prepare("UPDATE {$orders} SET status = ? WHERE id = ?")->execute([$to, $orderId]);
        OrderEvents::statusChanged($orderId, $from, $to);
    }

    /**
     * The order follows the delivery (only when the shop allows it): in transit / waiting -> shipped, delivered -> delivered, returned -> returned.
     * Only forward: a shipped order is never put back, a finished one is never touched.
     *
     * @return bool true when the order was moved
     */
    public function followDelivery(int $orderId, string $deliveryStatus): bool
    {
        $target = match ($deliveryStatus) {
            \App\Delivery\TrackingStatus::IN_TRANSIT, \App\Delivery\TrackingStatus::ARRIVED => OrderStatus::SHIPPED,
            \App\Delivery\TrackingStatus::DELIVERED => OrderStatus::DELIVERED,
            \App\Delivery\TrackingStatus::RETURNED => OrderStatus::RETURNED,
            default => null,
        };

        if ($target === null) {
            return false;
        }

        $rank = [OrderStatus::SHIPPED => 1, OrderStatus::DELIVERED => 2];

        return (bool) TransactionManager::transaction(function () use ($orderId, $target, $rank): bool {
            $pdo = Connection::getInstance();
            $orders = Connection::getQuotedTableName('orders');
            $stmt = $pdo->prepare("SELECT status FROM {$orders} WHERE id = ? FOR UPDATE");
            $stmt->execute([$orderId]);
            $status = $stmt->fetchColumn();

            if ($status === false) {
                return false;
            }

            $current = OrderStatus::normalize((string) $status);

            if (in_array($current, [OrderStatus::CANCELLED, OrderStatus::RETURNED, OrderStatus::COMPLETED], true) || $current === $target) {
                return false;
            }

            if ($target !== OrderStatus::RETURNED && isset($rank[$current]) && $rank[$current] >= $rank[$target]) {
                return false;
            }

            if (!OrderStatus::canMove($current, $target)) {
                return false;
            }

            $items = $pdo->prepare('SELECT variant_id, quantity FROM ' . Connection::getQuotedTableName('order_items') . ' WHERE order_id = ? ORDER BY id');
            $items->execute([$orderId]);
            $items = array_map(fn (array $i): array => ['variant_id' => (int) $i['variant_id'], 'quantity' => (int) $i['quantity']], $items->fetchAll(\PDO::FETCH_ASSOC));

            StockLock::variants(array_column($items, 'variant_id'));
            $this->move($orderId, $current, $target, $items, null);

            return true;
        });
    }
}
