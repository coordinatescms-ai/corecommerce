<?php

namespace App\Payment;

use App\Inventory\StockLock;
use App\Orders\OrderStatus;
use App\Orders\OrderStatusMover;
use App\Payment\Dto\PaymentStatus;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\TransactionManager;

/**
 * Orders that wait for an online payment forever keep the goods reserved. After a time they are cancelled and the goods go back on the shelf.
 * The shop never cancels on a guess: first it asks the gateway about every payment attempt (a lost webhook must not cost a paid order),
 * and an order whose gateway did not answer, or that has a recent attempt, is left for the next run.
 */
class AbandonedOrderService
{
    /** An attempt started within this many minutes means the buyer may be paying right now. */
    private const RECENT_ATTEMPT_MINUTES = 60;

    public function __construct(private PaymentService $payments, private OrderStatusMover $mover)
    {
    }

    /**
     * @return array{cancelled:int, confirmed:int, postponed:int}
     *         confirmed = turned out to be paid (the check found the payment); postponed = not sure now, the next run decides
     */
    public function cancelOlderThan(int $hours, int $limit = 100): array
    {
        $hours = max(1, $hours);
        $limit = max(1, min($limit, 1000));
        $pdo = Connection::getInstance();
        $orders = Connection::getQuotedTableName('orders');
        $payments = Connection::getQuotedTableName('payments');

        $stmt = $pdo->prepare(
            "SELECT o.id FROM {$orders} o WHERE o.status = ? AND o.created_at < (CURRENT_TIMESTAMP - INTERVAL {$hours} HOUR)
             AND NOT EXISTS (SELECT 1 FROM {$payments} p WHERE p.order_id = o.id AND p.created_at > (CURRENT_TIMESTAMP - INTERVAL " . self::RECENT_ATTEMPT_MINUTES . " MINUTE))
             ORDER BY o.id LIMIT {$limit}"
        );
        $stmt->execute([OrderStatus::AWAITING_PAYMENT]);
        $result = ['cancelled' => 0, 'confirmed' => 0, 'postponed' => 0];

        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $id = (int) $id;

            try {
                if (!$this->payments->settle($id)) {
                    $result['postponed']++;

                    continue;
                }

                $result[$this->cancel($id)]++;
            } catch (\Throwable $e) {
                $result['postponed']++;
                error_log("Unpaid order #{$id} was not cancelled: " . $e->getMessage());
            }
        }

        return $result;
    }

    /** @return 'cancelled'|'confirmed'|'postponed' */
    private function cancel(int $orderId): string
    {
        return (string) TransactionManager::transaction(function () use ($orderId): string {
            $pdo = Connection::getInstance();
            $stmt = $pdo->prepare('SELECT status FROM ' . Connection::getQuotedTableName('orders') . ' WHERE id = ? FOR UPDATE');
            $stmt->execute([$orderId]);
            $status = $stmt->fetchColumn();

            if ($status === false) {
                return 'postponed';
            }

            if (OrderStatus::normalize((string) $status) !== OrderStatus::AWAITING_PAYMENT) {
                return 'confirmed';   // the check above found the payment (or someone handled the order meanwhile)
            }

            $paid = $pdo->prepare('SELECT COUNT(*) FROM ' . Connection::getQuotedTableName('payments') . ' WHERE order_id = ? AND status = ?');
            $paid->execute([$orderId, PaymentStatus::PAID]);

            if ((int) $paid->fetchColumn() > 0) {
                return 'postponed';   // money is recorded for this order: a person decides, never the clock
            }

            $items = $pdo->prepare('SELECT variant_id, quantity FROM ' . Connection::getQuotedTableName('order_items') . ' WHERE order_id = ? ORDER BY id');
            $items->execute([$orderId]);
            $items = array_map(fn (array $i): array => ['variant_id' => (int) $i['variant_id'], 'quantity' => (int) $i['quantity']], $items->fetchAll(\PDO::FETCH_ASSOC));

            StockLock::variants(array_column($items, 'variant_id'));
            $this->mover->move($orderId, OrderStatus::AWAITING_PAYMENT, OrderStatus::CANCELLED, $items, null);

            // a payment that still comes later is recorded as money received on a cancelled order (see PaymentService::apply)
            $pdo->prepare('UPDATE ' . Connection::getQuotedTableName('payments') . " SET status = ?, message = 'order cancelled: not paid in time' WHERE order_id = ? AND status = ?")
                ->execute([PaymentStatus::FAILED, $orderId, PaymentStatus::PENDING]);

            return 'cancelled';
        });
    }
}
