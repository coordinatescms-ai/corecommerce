<?php

namespace App\Payment;

use App\Inventory\StockLock;
use App\Orders\OrderStatus;
use App\Orders\OrderStatusMover;
use App\Payment\Contracts\RefundableInterface;
use App\Payment\Contracts\StatusCheckInterface;
use App\Payment\Dto\PaymentAction;
use App\Payment\Dto\PaymentNotification;
use App\Payment\Dto\PaymentRequest;
use App\Payment\Dto\PaymentStatus;
use App\Payment\Exceptions\PaymentGatewayException;
use App\Services\PaymentMethodService;
use App\Support\Money;
use App\Support\StoreInfo;
use CoreCommerce\Core\Application;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\I18n\Translator;
use CoreCommerce\Core\TransactionManager;

/**
 * Online payments of orders. The one place that knows how a payment changes an order:
 *   begin()  - a payment attempt for an order that waits for payment -> what the browser must do;
 *   apply()  - a report of the gateway (webhook, status check) -> the payment and, when it is paid and the money matches, the order (awaiting_payment -> confirmed);
 *   refund() - the money back through the gateway.
 * Every report is applied at most once per state: a gateway repeating itself changes nothing.
 */
class PaymentService
{
    /** A payment attempt is asked about at most this often when the buyer comes back (seconds). */
    private const CHECK_PAUSE = 20;

    public function __construct(
        private GatewayRegistry $gateways,
        private PaymentMethodService $methods,
        private OrderStatusMover $mover,
        private StoreInfo $store,
        private Translator $translator
    ) {
    }

    // ------------------------------------------------------------------ before the payment

    /** The order as the payment needs it, or null. */
    public function order(int $orderId): ?array
    {
        $stmt = Connection::getInstance()->prepare('SELECT id, user_id, status, total, currency, customer_email, locale, payment_method_id FROM ' . Connection::getQuotedTableName('orders') . ' WHERE id = ?');
        $stmt->execute([$orderId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        $method = $row['payment_method_id'] !== null ? $this->methods->find((int) $row['payment_method_id']) : null;

        return [
            'id' => (int) $row['id'], 'user_id' => $row['user_id'] !== null ? (int) $row['user_id'] : null, 'status' => OrderStatus::normalize((string) $row['status']),
            'total_cents' => Money::cents((string) $row['total']), 'currency' => (string) $row['currency'], 'email' => (string) $row['customer_email'], 'locale' => (string) $row['locale'],
            'gateway' => $method !== null ? $method['gateway'] : null,
        ];
    }

    /** Can the buyer still pay this order online right now? */
    public function canPay(array $order): bool
    {
        return $order['status'] === OrderStatus::AWAITING_PAYMENT
            && $order['gateway'] !== null
            && $this->gateways->isOnline($order['gateway'])
            && $this->gateways->get($order['gateway'])->isAvailable($order['currency']);
    }

    /** The gateway of the order, only when it takes money online. */
    public function gatewayOf(array $order): ?PaymentGatewayInterface
    {
        return $order['gateway'] !== null && $this->gateways->isOnline($order['gateway']) ? $this->gateways->get($order['gateway']) : null;
    }

    /**
     * Starts a payment attempt.
     *
     * @throws PaymentGatewayException the order cannot be paid now (the message is for the log)
     */
    public function begin(int $orderId): PaymentAction
    {
        $order = $this->order($orderId);

        if ($order === null || !$this->canPay($order)) {
            throw new PaymentGatewayException("Order #{$orderId} cannot be paid online now.");
        }

        $gateway = $this->gateways->get((string) $order['gateway']);
        $base = $this->baseUrl();
        $reference = $orderId . '-' . bin2hex(random_bytes(4));

        $request = new PaymentRequest(
            $orderId,
            $reference,
            $order['total_cents'],
            $order['currency'],
            (string) $this->translator->trans('payment_order_description', ['order' => (string) $orderId]),
            $order['email'],
            $order['locale'] !== '' ? $order['locale'] : 'en',
            $base . '/payment/return/' . $this->returnToken($orderId),
            $base . '/payment/webhook/' . $gateway->code()
        );

        // The action is built first: a gateway that refuses must not leave a "pending" attempt behind.
        $action = $gateway->initiate($request);

        Connection::getInstance()->prepare('INSERT INTO ' . Connection::getQuotedTableName('payments') . ' (order_id, gateway, reference, amount, currency, status, external_id) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$orderId, $gateway->code(), $reference, Money::format($order['total_cents']), $order['currency'], PaymentStatus::PENDING, $action->externalId]);

        return $action;
    }

    // ------------------------------------------------------------------ after the payment

    /**
     * Applies a report of the gateway.
     *
     * @return string paid | failed | pending | refunded | partially_refunded | ignored | mismatch | unknown
     */
    public function apply(string $gatewayCode, PaymentNotification $n): string
    {
        // A refund report must wait for a refund of the admin that is being made right now: the report may already include it.
        if ($n->status === PaymentStatus::REFUNDED) {
            $stmt = Connection::getInstance()->prepare('SELECT id FROM ' . Connection::getQuotedTableName('payments') . ' WHERE reference = ?');
            $stmt->execute([$n->reference]);
            $id = $stmt->fetchColumn();

            if ($id !== false) {
                $result = $this->withRefundLock((int) $id, 20, fn (): string => $this->applyNow($gatewayCode, $n));

                return $result ?? 'ignored';
            }
        }

        return $this->applyNow($gatewayCode, $n);
    }

    private function applyNow(string $gatewayCode, PaymentNotification $n): string
    {
        return (string) TransactionManager::transaction(function () use ($gatewayCode, $n): string {
            $table = Connection::getQuotedTableName('payments');
            $pdo = Connection::getInstance();
            $stmt = $pdo->prepare("SELECT * FROM {$table} WHERE reference = ? FOR UPDATE");
            $stmt->execute([$n->reference]);
            $payment = $stmt->fetch(\PDO::FETCH_ASSOC);

            // A report about a payment this shop did not start (or of another gateway) is not ours to apply.
            if (!$payment || $payment['gateway'] !== $gatewayCode) {
                return 'unknown';
            }

            $current = (string) $payment['status'];
            $message = $n->message !== null ? mb_substr($n->message, 0, 255) : null;

            if ($n->status === PaymentStatus::PAID) {
                // What the gateway really took must be what the order costs: the browser (or a forged address) never decides the amount.
                if ($n->amountCents !== Money::cents((string) $payment['amount']) || strtoupper($n->currency) !== strtoupper((string) $payment['currency'])) {
                    error_log("Payment {$n->reference}: the gateway took {$n->amountCents} {$n->currency}, expected {$payment['amount']} {$payment['currency']}. Not applied.");
                    $pdo->prepare("UPDATE {$table} SET message = ? WHERE id = ? AND status = 'pending'")->execute(['amount mismatch', $payment['id']]);

                    return 'mismatch';
                }

                if ($current === PaymentStatus::PAID || $current === PaymentStatus::REFUNDED) {
                    return 'ignored';   // the gateway repeats itself
                }

                $pdo->prepare("UPDATE {$table} SET status = ?, external_id = COALESCE(?, external_id), message = ?, paid_at = CURRENT_TIMESTAMP WHERE id = ?")
                    ->execute([PaymentStatus::PAID, $n->externalId, $message, $payment['id']]);
                $this->confirmOrder((int) $payment['order_id'], (string) $payment['reference']);

                return 'paid';
            }

            if ($n->status === PaymentStatus::REFUNDED) {
                if ($current !== PaymentStatus::PAID) {
                    return 'ignored';
                }

                // The gateway states the total refunded so far: only what is more than the shop already knows is new.
                return $this->recordRefund($payment, min($n->amountCents, Money::cents((string) $payment['amount'])) - Money::cents((string) $payment['refunded_amount']), null, 'gateway', $message);
            }

            // failed / pending: only a payment that is still waiting can change (a late "failure" never undoes a payment)
            if ($current !== PaymentStatus::PENDING) {
                return 'ignored';
            }

            $pdo->prepare("UPDATE {$table} SET status = ?, external_id = COALESCE(?, external_id), message = ? WHERE id = ?")
                ->execute([$n->status, $n->externalId, $message, $payment['id']]);

            return $n->status;
        });
    }

    /** awaiting_payment -> confirmed (the goods stay reserved: same stock group, so the warehouse is not touched). */
    private function confirmOrder(int $orderId, string $reference): void
    {
        $pdo = Connection::getInstance();
        $orders = Connection::getQuotedTableName('orders');
        $stmt = $pdo->prepare("SELECT status FROM {$orders} WHERE id = ? FOR UPDATE");
        $stmt->execute([$orderId]);
        $status = $stmt->fetchColumn();

        if ($status === false) {
            return;
        }

        $current = OrderStatus::normalize((string) $status);

        if ($current !== OrderStatus::AWAITING_PAYMENT) {
            // Paid, but the order is not waiting any more (cancelled meanwhile, or paid twice): the money is recorded, a person must decide.
            error_log("Payment {$reference} is paid but order #{$orderId} is \"{$current}\".");

            return;
        }

        $items = $pdo->prepare('SELECT variant_id, quantity FROM ' . Connection::getQuotedTableName('order_items') . ' WHERE order_id = ? ORDER BY id');
        $items->execute([$orderId]);
        $items = array_map(fn (array $i): array => ['variant_id' => (int) $i['variant_id'], 'quantity' => (int) $i['quantity']], $items->fetchAll(\PDO::FETCH_ASSOC));

        StockLock::variants(array_column($items, 'variant_id'));
        $this->mover->move($orderId, $current, OrderStatus::CONFIRMED, $items, null);
    }

    /**
     * The buyer is back and the order still waits: ask the gateway about the newest attempt (a lost webhook is not a lost payment).
     * Never throws; at most once per CHECK_PAUSE seconds per attempt.
     */
    public function refresh(int $orderId): void
    {
        try {
            $table = Connection::getQuotedTableName('payments');
            $stmt = Connection::getInstance()->prepare("SELECT reference, gateway, external_id, TIMESTAMPDIFF(SECOND, updated_at, CURRENT_TIMESTAMP) AS age FROM {$table} WHERE order_id = ? AND status = ? ORDER BY id DESC LIMIT 1");
            $stmt->execute([$orderId, PaymentStatus::PENDING]);
            $payment = $stmt->fetch(\PDO::FETCH_ASSOC);

            if ($payment && (int) $payment['age'] >= self::CHECK_PAUSE) {
                $this->check((string) $payment['gateway'], (string) $payment['reference'], $payment['external_id']);
            }
        } catch (\Throwable $e) {
            error_log("Payment status check of order #{$orderId} failed: " . $e->getMessage());
        }
    }

    /**
     * Asks the gateway about EVERY attempt of the order that still waits (no pause): what the shop must know before it gives up on an order.
     *
     * @return bool false when a gateway that could be asked did not answer: the shop is not sure then, and must not cancel the order
     */
    public function settle(int $orderId): bool
    {
        $stmt = Connection::getInstance()->prepare('SELECT reference, gateway, external_id FROM ' . Connection::getQuotedTableName('payments') . ' WHERE order_id = ? AND status = ? ORDER BY id');
        $stmt->execute([$orderId, PaymentStatus::PENDING]);
        $sure = true;

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $payment) {
            try {
                $this->check((string) $payment['gateway'], (string) $payment['reference'], $payment['external_id']);
            } catch (\Throwable $e) {
                $sure = false;
                error_log("Payment {$payment['reference']} could not be checked: " . $e->getMessage());
            }
        }

        return $sure;
    }

    /** Asks the gateway about one attempt and applies the answer. A gateway that cannot be asked is skipped. @throws PaymentGatewayException the gateway is unreachable */
    private function check(string $gatewayCode, string $reference, ?string $externalId = null): void
    {
        if (!$this->gateways->has($gatewayCode) || !($this->gateways->get($gatewayCode) instanceof StatusCheckInterface)) {
            return;
        }

        $report = $this->gateways->get($gatewayCode)->fetchStatus($reference, $externalId);

        if ($report !== null) {
            $this->apply($gatewayCode, $report);
        }

        Connection::getInstance()->prepare('UPDATE ' . Connection::getQuotedTableName('payments') . ' SET updated_at = CURRENT_TIMESTAMP WHERE reference = ?')->execute([$reference]);
    }

    /**
     * The payment attempts of an order for the admin card, newest first.
     *
     * @return array<int,array<string,mixed>>
     */
    public function forOrder(int $orderId): array
    {
        $stmt = Connection::getInstance()->prepare('SELECT * FROM ' . Connection::getQuotedTableName('payments') . ' WHERE order_id = ? ORDER BY id DESC');
        $stmt->execute([$orderId]);
        $payments = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $history = [];

        if ($payments !== []) {
            $ids = array_map(static fn (array $r): int => (int) $r['id'], $payments);
            $in = implode(',', array_fill(0, count($ids), '?'));
            $refunds = Connection::getInstance()->prepare('SELECT * FROM ' . Connection::getQuotedTableName('payment_refunds') . " WHERE payment_id IN ({$in}) ORDER BY id");
            $refunds->execute($ids);

            foreach ($refunds->fetchAll(\PDO::FETCH_ASSOC) as $refund) {
                $history[(int) $refund['payment_id']][] = [
                    'amount' => $refund['amount'], 'currency' => $refund['currency'], 'source' => $refund['source'],
                    'admin_id' => $refund['admin_id'] !== null ? (int) $refund['admin_id'] : null, 'created_at' => new \DateTimeImmutable((string) $refund['created_at']),
                ];
            }
        }

        $rows = [];

        foreach ($payments as $row) {
            $known = $this->gateways->has($row['gateway']);
            $left = Money::cents((string) $row['amount']) - Money::cents((string) $row['refunded_amount']);
            $rows[] = [
                'id' => (int) $row['id'], 'gateway' => $row['gateway'], 'gateway_label' => $known ? $this->gateways->get($row['gateway'])->labelKey() : null,
                'reference' => $row['reference'], 'amount' => $row['amount'], 'currency' => $row['currency'], 'status' => $row['status'],
                'external_id' => $row['external_id'], 'message' => $row['message'], 'created_at' => new \DateTimeImmutable((string) $row['created_at']), 'paid_at' => $row['paid_at'] !== null ? new \DateTimeImmutable((string) $row['paid_at']) : null,
                'refunded' => $row['refunded_amount'], 'refunded_cents' => Money::cents((string) $row['refunded_amount']), 'left' => Money::format($left), 'refunds' => $history[(int) $row['id']] ?? [],
                'can_refund' => $row['status'] === PaymentStatus::PAID && $left > 0 && $known && $this->gateways->get($row['gateway']) instanceof RefundableInterface,
            ];
        }

        return $rows;
    }

    /** The newest payment attempt of the order, or null. @return array{status:string,gateway:string,reference:string}|null */
    public function latest(int $orderId): ?array
    {
        $stmt = Connection::getInstance()->prepare('SELECT status, gateway, reference FROM ' . Connection::getQuotedTableName('payments') . ' WHERE order_id = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$orderId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Gives money of a paid payment back through the gateway: all that is left, or a part of it. The order is not touched: cancelling it is a decision of the shop.
     * A payment can be refunded in several parts; it becomes "refunded" when nothing is left.
     *
     * @param ?int $amountCents how much to give back; null = everything that is left
     * @return int cents given back now
     * @throws \InvalidArgumentException the amount is not more than zero or is more than what is left
     * @throws PaymentGatewayException    the payment cannot be refunded, another refund of it is running, or the gateway refused
     */
    public function refund(string $reference, ?int $adminId = null, ?int $amountCents = null): int
    {
        $table = Connection::getQuotedTableName('payments');
        $stmt = Connection::getInstance()->prepare("SELECT id FROM {$table} WHERE reference = ?");
        $stmt->execute([$reference]);
        $id = $stmt->fetchColumn();

        if ($id === false) {
            throw new PaymentGatewayException("Payment {$reference} cannot be refunded.");
        }

        // One refund of a payment at a time: two clicks must not give the money back twice.
        $done = $this->withRefundLock((int) $id, 0, function () use ($table, $id, $reference, $adminId, $amountCents): int {
            $stmt = Connection::getInstance()->prepare("SELECT * FROM {$table} WHERE id = ?");
            $stmt->execute([$id]);
            $payment = $stmt->fetch(\PDO::FETCH_ASSOC);

            if (!$payment || $payment['status'] !== PaymentStatus::PAID || !$this->gateways->has($payment['gateway'])) {
                throw new PaymentGatewayException("Payment {$reference} cannot be refunded.");
            }

            $gateway = $this->gateways->get($payment['gateway']);

            if (!$gateway instanceof RefundableInterface) {
                throw new PaymentGatewayException("Gateway {$payment['gateway']} cannot refund.");
            }

            $left = Money::cents((string) $payment['amount']) - Money::cents((string) $payment['refunded_amount']);
            $amountCents ??= $left;

            if ($amountCents <= 0 || $amountCents > $left) {
                throw new \InvalidArgumentException("Refund of {$amountCents} of payment {$reference}: {$left} is left.");
            }

            $gateway->refund($reference, $amountCents, (string) $payment['currency'], $payment['external_id'], bin2hex(random_bytes(8)));

            try {
                $this->recordRefund($payment, $amountCents, $adminId, 'admin', $adminId !== null ? "refunded by admin #{$adminId}" : 'refunded');
            } catch (\Throwable $e) {
                // The money has gone back, the record did not succeed: it must be loud, a person has to fix the books.
                error_log("Payment {$reference}: {$amountCents} was refunded by the gateway but NOT recorded: " . $e->getMessage());

                throw $e;
            }

            error_log("Payment {$reference}: refunded " . Money::format($amountCents) . " {$payment['currency']}" . ($adminId !== null ? " by admin #{$adminId}" : '') . '.');

            return $amountCents;
        });

        if ($done === null) {
            throw new PaymentGatewayException("Another refund of payment {$reference} is in progress.");
        }

        return $done;
    }

    /**
     * The refund button of the admin: the payment must belong to the order.
     *
     * @return int cents given back
     * @throws \InvalidArgumentException a wrong amount
     * @throws PaymentGatewayException
     */
    public function refundOfOrder(int $orderId, int $paymentId, ?int $adminId, ?int $amountCents = null): int
    {
        $stmt = Connection::getInstance()->prepare('SELECT reference FROM ' . Connection::getQuotedTableName('payments') . ' WHERE id = ? AND order_id = ?');
        $stmt->execute([$paymentId, $orderId]);
        $reference = $stmt->fetchColumn();

        if ($reference === false) {
            throw new PaymentGatewayException("Payment #{$paymentId} is not a payment of order #{$orderId}.");
        }

        return $this->refund((string) $reference, $adminId, $amountCents);
    }

    /**
     * Writes down money that went back: adds it to the payment, closes the payment when nothing is left, keeps the history.
     *
     * @param array<string,mixed> $payment a row of payments
     * @return string refunded | partially_refunded | ignored (nothing new)
     */
    private function recordRefund(array $payment, int $newCents, ?int $adminId, string $source, ?string $message): string
    {
        if ($newCents <= 0) {
            return 'ignored';
        }

        return (string) TransactionManager::transaction(function () use ($payment, $newCents, $adminId, $source, $message): string {
            $pdo = Connection::getInstance();
            $table = Connection::getQuotedTableName('payments');
            // The row is read again under a lock: what was written a moment ago by another request counts.
            $stmt = $pdo->prepare("SELECT order_id, amount, refunded_amount, status FROM {$table} WHERE id = ? FOR UPDATE");
            $stmt->execute([$payment['id']]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            $full = Money::cents((string) $row['amount']);
            $total = min($full, Money::cents((string) $row['refunded_amount']) + $newCents);
            $added = $total - Money::cents((string) $row['refunded_amount']);

            if ($row['status'] !== PaymentStatus::PAID || $added <= 0) {
                return 'ignored';
            }

            $closed = $total >= $full;
            $pdo->prepare("UPDATE {$table} SET refunded_amount = ?, status = ?, message = ? WHERE id = ?")
                ->execute([Money::format($total), $closed ? PaymentStatus::REFUNDED : PaymentStatus::PAID, $message, $payment['id']]);
            $pdo->prepare('INSERT INTO ' . Connection::getQuotedTableName('payment_refunds') . ' (payment_id, amount, currency, admin_id, source) VALUES (?, ?, ?, ?, ?)')
                ->execute([$payment['id'], Money::format($added), $payment['currency'], $adminId, $source]);
            PaymentEvents::refunded(['order_id' => (int) $row['order_id'], 'payment_id' => (int) $payment['id'], 'amount' => Money::format($added), 'currency' => (string) $payment['currency'], 'source' => $source]);

            return $closed ? 'refunded' : 'partially_refunded';
        });
    }

    /**
     * Runs the callback while holding the refund lock of the payment (a server-wide named lock, released at the end).
     *
     * @return mixed null when the lock was not obtained within $waitSeconds
     */
    private function withRefundLock(int $paymentId, int $waitSeconds, callable $callback): mixed
    {
        $pdo = Connection::getInstance();
        $name = 'refund-' . substr(sha1(Connection::getQuotedTableName('payments')), 0, 12) . '-' . $paymentId;
        $stmt = $pdo->prepare('SELECT GET_LOCK(?, ?)');
        $stmt->execute([$name, $waitSeconds]);

        if ((int) $stmt->fetchColumn() !== 1) {
            return null;
        }

        try {
            return $callback();
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
        }
    }

    // ------------------------------------------------------------------ the address the buyer comes back to

    /** "<order id>.<32 hex>": proves the address was made by this shop; it only lets the page show the state of that order. */
    public function returnToken(int $orderId): string
    {
        return $orderId . '.' . substr(hash_hmac('sha256', 'payment-return|' . $orderId, $this->key()), 0, 32);
    }

    /** @return ?int the order id when the token is genuine */
    public function orderFromToken(string $token): ?int
    {
        if (!preg_match('/^([0-9]{1,18})\.([a-f0-9]{32})$/', $token, $m)) {
            return null;
        }

        return hash_equals($this->returnToken((int) $m[1]), $token) ? (int) $m[1] : null;
    }

    private function baseUrl(): string
    {
        $url = $this->store->getSiteUrl() ?? (string) Application::getInstance()->getConfig('app.url');

        if ($url === '') {
            throw new PaymentGatewayException('The site address is not set: the gateway cannot call the shop back.');
        }

        return rtrim($url, '/');
    }

    private function key(): string
    {
        $key = (string) Application::getInstance()->getConfig('app.key');

        if (strlen($key) < 16) {
            throw new PaymentGatewayException('APP_KEY is too short to sign the return address.');
        }

        return $key;
    }
}
