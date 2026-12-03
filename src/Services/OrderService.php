<?php

namespace App\Services;

use App\Orders\OrderStatus;
use App\Support\Money;
use CoreCommerce\Core\Database\Connection;

/** Stores orders. Everything an order shows later is a copy made here (names, prices, lines), so editing the catalog never rewrites history. */
class OrderService
{
    /**
     * Call inside the checkout transaction.
     *
     * @param array{user_id:?int,currency:string,customer_name:string,customer_email:string,customer_phone:string,country:string,region:?string,shipping_address:string,subtotal_cents:int,delivery_cents:int,total_cents:int,delivery_method_name:string,payment_method_id:int,payment_method_name:string,lines:array,prices_include_tax:bool,comment:string,locale:string,status?:string} $order
     * @param array<int,array{product_id:int,variant_id:int,sku:?string,name:string,options:array,quantity:int,price_cents:int}> $items
     * @return int order id
     */
    public function create(array $order, array $items): int
    {
        $pdo = Connection::getInstance();
        $orders = Connection::getQuotedTableName('orders');
        $lines = Connection::getQuotedTableName('order_items');

        $pdo->prepare("INSERT INTO {$orders} (user_id, status, total, currency, customer_name, customer_email, customer_phone, country, region, postcode, shipping_address, subtotal, delivery_cost,
                delivery_method_name, payment_method_id, payment_method_name, lines_json, prices_include_tax, comment, locale)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")->execute([
            $order['user_id'], $order['status'] ?? OrderStatus::NEW, Money::format($order['total_cents']), $order['currency'], $order['customer_name'], $order['customer_email'], $order['customer_phone'],
            $order['country'], $order['region'], $order['postcode'] ?? null, $order['shipping_address'] !== '' ? $order['shipping_address'] : null, Money::format($order['subtotal_cents']), Money::format($order['delivery_cents']),
            $order['delivery_method_name'], $order['payment_method_id'], $order['payment_method_name'],
            json_encode($order['lines'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $order['prices_include_tax'] ? 1 : 0, $order['comment'] !== '' ? $order['comment'] : null, $order['locale'],
        ]);
        $orderId = (int) $pdo->lastInsertId();

        $stmt = $pdo->prepare("INSERT INTO {$lines} (order_id, product_id, variant_id, sku, name, options_json, quantity, price, line_total) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");

        foreach ($items as $item) {
            $stmt->execute([
                $orderId, $item['product_id'], $item['variant_id'], $item['sku'], $item['name'],
                json_encode($item['options'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $item['quantity'],
                Money::format($item['price_cents']), Money::format($item['price_cents'] * $item['quantity']),
            ]);
        }

        return $orderId;
    }
}
