<?php

declare(strict_types=1);

namespace App\Accounting;

use CoreCommerce\Core\Database\Connection;

/** Builds the neutral document of an order (an invoice) or of a refund (a credit note: the lines of the order, the total is the refunded amount). */
class AccountingDocumentFactory
{
    /** @throws \RuntimeException when the order does not exist */
    public function invoice(int $orderId): AccountingDocument
    {
        return $this->build($orderId, AccountingDocument::INVOICE, null);
    }

    /** @param string $amount the refunded amount, "12.50" */
    public function creditNote(int $orderId, string $amount): AccountingDocument
    {
        return $this->build($orderId, AccountingDocument::CREDIT_NOTE, $amount);
    }

    private function build(int $orderId, string $type, ?string $amount): AccountingDocument
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare('SELECT * FROM ' . Connection::getQuotedTableName('orders') . ' WHERE id = ?');
        $stmt->execute([$orderId]);
        $order = $stmt->fetch(\PDO::FETCH_ASSOC);

        if ($order === false) {
            throw new \RuntimeException("Order {$orderId} does not exist.");
        }

        $stmt = $pdo->prepare('SELECT sku, name, quantity, price, line_total FROM ' . Connection::getQuotedTableName('order_items') . ' WHERE order_id = ? ORDER BY id');
        $stmt->execute([$orderId]);
        $lines = array_map(static fn (array $row): array => [
            'sku' => (string) $row['sku'],
            'name' => (string) $row['name'],
            'quantity' => (int) $row['quantity'],
            'unit_price' => (string) $row['price'],
            'line_total' => (string) $row['line_total'],
        ], $stmt->fetchAll(\PDO::FETCH_ASSOC));

        $adjustments = json_decode((string) $order['lines_json'], true);

        return new AccountingDocument(
            $type,
            $orderId,
            (string) $order['currency'],
            (string) $order['created_at'],
            (string) $order['locale'],
            [
                'name' => (string) $order['customer_name'],
                'email' => (string) $order['customer_email'],
                'phone' => (string) $order['customer_phone'],
                'country' => (string) $order['country'],
                'region' => (string) $order['region'],
                'postcode' => (string) $order['postcode'],
                'address' => (string) $order['shipping_address'],
            ],
            $lines,
            is_array($adjustments) ? array_values(array_filter($adjustments, 'is_array')) : [],
            (string) $order['subtotal'],
            (string) $order['delivery_method_name'],
            (string) $order['delivery_cost'],
            $amount ?? (string) $order['total'],
            (bool) $order['prices_include_tax'],
            (string) $order['payment_method_name']
        );
    }
}
