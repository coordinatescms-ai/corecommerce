<?php

namespace App\Services;

use App\Delivery\CarrierRegistry;
use App\Delivery\IsoCountries;
use App\Delivery\ShipmentService;
use App\Inventory\StockException;
use App\Inventory\StockLock;
use App\Inventory\InventoryProviderInterface;
use App\Orders\OrderStatus;
use App\Orders\OrderStatusMover;
use App\Support\Money;
use App\Support\PhoneMask;
use App\Support\StoreInfo;
use App\Tax\TaxItem;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\TransactionManager;

/**
 * The orders of the admin panel: list with filters, the card, editing (contacts, goods, status), manual creation and deletion.
 * Everything that touches several tables runs in one transaction, and the stock follows the status (see OrderStatus):
 * goods of an open order are reserved, shipping sells them, cancelling releases them, a return puts them back.
 */
class OrderAdminService
{
    public const PER_PAGE = 20;
    public const NAME_MAX = 150;
    public const EMAIL_MAX = 190;
    public const ADDRESS_MAX = 500;
    public const COMMENT_MAX = 1000;
    public const SEARCH_MAX = 100;
    public const MAX_LINES = 100;
    public const MAX_QUANTITY = 9999;

    public function __construct(
        private InventoryProviderInterface $inventory,
        private CheckoutPricingService $pricing,
        private StoreInfo $store,
        private ShipmentService $shipments,
        private PaymentMethodService $payments,
        private DeliveryMethodService $delivery,
        private CurrencyService $currencies,
        private OrderService $orders,
        private StorefrontProductService $storefront,
        private CheckoutCountryService $countries,
        private DeliverySettingsService $deliverySettings,
        private CarrierRegistry $carriers,
    ) {
    }

    // ---------------------------------------------------------------- list

    /**
     * @param array{q?:string,status?:string} $filters
     * @return array{rows:array<int,array<string,mixed>>,total:int,page:int,pages:int,q:string,status:string}
     */
    public function list(array $filters, int $page): array
    {
        $q = trim(mb_substr((string) ($filters['q'] ?? ''), 0, self::SEARCH_MAX));
        $status = (string) ($filters['status'] ?? '');
        $status = OrderStatus::isValid($status) ? $status : '';
        $pdo = Connection::getInstance();
        $orders = Connection::getQuotedTableName('orders');
        $users = Connection::getQuotedTableName('users');
        $where = [];
        $args = [];

        if ($status !== '') {
            $where[] = 'o.status = ?';
            $args[] = $status;
        }

        if ($q !== '') {
            $like = '%' . addcslashes($q, '\\%_') . '%';
            $parts = ['o.customer_name LIKE ?', 'o.customer_email LIKE ?', 'u.name LIKE ?'];
            $args2 = [$like, $like, $like];
            $id = ltrim($q, '#');

            if (ctype_digit($id) && strlen($id) <= 18) {
                array_unshift($parts, 'o.id = ?');
                array_unshift($args2, (int) $id);
            }

            $digits = preg_replace('/\D+/', '', $q) ?? '';

            // Only something that looks like a phone number is looked up among phones: "Buyer 123" must not match every number containing 123.
            if (strlen($digits) >= 3 && preg_match('/^[\d\s+().\-]+$/', $q)) {
                $parts[] = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(o.customer_phone, ' ', ''), '(', ''), ')', ''), '-', ''), '+', '') LIKE ?";
                $args2[] = '%' . $digits . '%';
            }

            $where[] = '(' . implode(' OR ', $parts) . ')';
            $args = array_merge($args, $args2);
        }

        $clause = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
        $count = $pdo->prepare("SELECT COUNT(*) FROM {$orders} o LEFT JOIN {$users} u ON u.id = o.user_id{$clause}");
        $count->execute($args);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = max(1, min($page, $pages));

        $stmt = $pdo->prepare(
            "SELECT o.id, COALESCE(NULLIF(o.customer_name, ''), u.name) AS customer, o.customer_phone AS phone, o.total, o.currency, o.status,
                    o.payment_method_name AS payment, o.delivery_method_name AS delivery, o.created_at
               FROM {$orders} o LEFT JOIN {$users} u ON u.id = o.user_id{$clause}
              ORDER BY o.created_at DESC, o.id DESC LIMIT " . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE)
        );
        $stmt->execute($args);
        $rows = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $row['status'] = OrderStatus::normalize((string) $row['status']);
            $row['total'] = (float) $row['total'];
            $row['created_at'] = new \DateTimeImmutable((string) $row['created_at']);
            $rows[] = $row;
        }

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'q' => $q, 'status' => $status];
    }

    // ---------------------------------------------------------------- one order

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        $pdo = Connection::getInstance();
        $orders = Connection::getQuotedTableName('orders');
        $stmt = $pdo->prepare("SELECT * FROM {$orders} WHERE id = ?");
        $stmt->execute([$id]);
        $order = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$order) {
            return null;
        }

        $order['status'] = OrderStatus::normalize((string) $order['status']);
        $order['items'] = $this->items($id);
        $lines = json_decode((string) $order['lines_json'], true);
        $order['lines'] = is_array($lines) ? $lines : [];
        $order['shipments'] = $this->shipmentRows($id);
        $order['choices'] = OrderStatus::choices($order['status']);
        $order['editable'] = OrderStatus::editable($order['status']);
        $order['deletable'] = OrderStatus::deletable($order['status']) && !$this->hasWaybill($order['shipments']);
        $order['created_at'] = new \DateTimeImmutable((string) $order['created_at']);

        return $order;
    }

    /** @return array<int,array<string,mixed>> */
    private function items(int $orderId): array
    {
        $table = Connection::getQuotedTableName('order_items');
        $stmt = Connection::getInstance()->prepare("SELECT * FROM {$table} WHERE order_id = ? ORDER BY id");
        $stmt->execute([$orderId]);
        $items = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $options = json_decode((string) $row['options_json'], true);
            $items[] = [
                'id' => (int) $row['id'], 'product_id' => (int) $row['product_id'], 'variant_id' => (int) $row['variant_id'], 'sku' => (string) $row['sku'],
                'name' => (string) $row['name'], 'options' => is_array($options) ? $options : [], 'quantity' => (int) $row['quantity'],
                'price' => (string) $row['price'], 'line_total' => (string) $row['line_total'],
            ];
        }

        return $items;
    }

    /** @return array<int,array<string,mixed>> */
    private function shipmentRows(int $orderId): array
    {
        $table = Connection::getQuotedTableName('order_shipments');
        $stmt = Connection::getInstance()->prepare("SELECT * FROM {$table} WHERE order_id = ? ORDER BY id");
        $stmt->execute([$orderId]);
        $rows = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $destination = json_decode((string) $row['destination'], true);
            $row['destination'] = is_array($destination) ? $destination : [];
            $row['destination_lines'] = $this->destinationLines((string) $row['carrier'], $row['destination']);
            $row['status_checked_at'] = $row['status_checked_at'] !== null ? new \DateTimeImmutable((string) $row['status_checked_at']) : null;
            $row['can_track'] = $row['status'] === 'created' && $this->carriers->has((string) $row['carrier']) && $this->carriers->get((string) $row['carrier']) instanceof \App\Delivery\Contracts\TrackingProviderInterface;
            $row['can_print'] = $row['status'] === 'created' && $this->carriers->has((string) $row['carrier']) && $this->carriers->get((string) $row['carrier']) instanceof \App\Delivery\Contracts\LabelProviderInterface;
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * What the buyer chose, as readable lines: the fields of the carrier with their labels (the text of a chosen city or branch, not its identifier).
     *
     * @param array<string,mixed> $destination
     * @return array<int,array{label:string,value:string}>
     */
    private function destinationLines(string $carrier, array $destination): array
    {
        if (!$this->carriers->has($carrier)) {
            return [];
        }

        $lines = [];

        foreach ($this->carriers->get($carrier)->destinationFields() as $field) {
            if ($field->labelOf !== null) {
                continue; // the readable name is shown instead of the field it describes
            }

            $value = $destination[$field->key . '_name'] ?? $destination[$field->key] ?? '';

            if (is_string($value) && $value !== '') {
                $lines[] = ['label' => $field->labelKey, 'value' => $value];
            }
        }

        return $lines;
    }

    private function hasWaybill(array $shipments): bool
    {
        foreach ($shipments as $shipment) {
            if (($shipment['tracking_number'] ?? '') !== '' && $shipment['tracking_number'] !== null) {
                return true;
            }
        }

        return false;
    }

    /** "Retry" of a failed waybill. */
    public function retryShipment(int $orderId, int $shipmentId): bool
    {
        foreach ($this->shipmentRows($orderId) as $shipment) {
            if ((int) $shipment['id'] === $shipmentId) {
                return $this->shipments->retry($shipmentId);
            }
        }

        return false;
    }

    // ---------------------------------------------------------------- the form

    /** What the "new order" form starts with. @return array<string,mixed> */
    public function blank(int $userId = 0): array
    {
        $country = $this->countries->resolve() ?? ($this->deliverySettings->countries()[0] ?? '');
        $values = [
            'customer_name' => '', 'customer_email' => '', 'customer_phone' => '', 'country' => $country, 'shipping_address' => '', 'comment' => '',
            'delivery_method_id' => '', 'delivery_cost' => '0.00', 'payment_method_id' => '', 'status' => '', 'items' => [], 'user_id' => '',
        ];
        $user = $userId > 0 ? $this->user($userId) : null;

        if ($user !== null) {
            $values['user_id'] = (string) $user['id'];
            $values['customer_name'] = mb_substr((string) $user['name'], 0, self::NAME_MAX);
            $values['customer_email'] = mb_substr((string) $user['email'], 0, self::EMAIL_MAX);
            $values['customer_phone'] = (string) ($user['phone'] ?? '');
            $values['shipping_address'] = mb_substr((string) ($user['address'] ?? ''), 0, self::ADDRESS_MAX);
        }

        return $values;
    }

    /** @return array<string,mixed>|null the buyer an order is made for (by an administrator) */
    private function user(int $id): ?array
    {
        $stmt = Connection::getInstance()->prepare('SELECT id, name, email, phone, address FROM ' . Connection::getQuotedTableName('users') . ' WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /** @return array{delivery:array<int,array<string,mixed>>,payment:array<int,array<string,mixed>>} the methods the form offers */
    public function methods(): array
    {
        return [
            'delivery' => array_map(fn (array $m): array => ['id' => $m['id'], 'name' => $m['name'], 'price' => Money::format($m['price_cents'])], $this->delivery->available()),
            'payment' => array_map(fn (array $m): array => ['id' => $m['id'], 'name' => $m['name'], 'online' => $m['gateway'] !== 'offline'], $this->payments->available()),
        ];
    }

    /**
     * SKUs for the "add a product" search: name or SKU contains the text.
     *
     * @return array<int,array{variant_id:int,name:string,sku:string,options:string[],price:string,available:int}>
     */
    public function products(string $query): array
    {
        $query = trim(mb_substr($query, 0, self::SEARCH_MAX));
        $variants = Connection::getQuotedTableName('product_variants');
        $products = Connection::getQuotedTableName('products');
        $like = '%' . addcslashes($query, '\\%_') . '%';
        $stmt = Connection::getInstance()->prepare(
            "SELECT v.id, v.sku, v.price, p.name FROM {$variants} v JOIN {$products} p ON p.id = v.product_id
              WHERE v.is_active = 1" . ($query === '' ? '' : ' AND (p.name LIKE ? OR v.sku LIKE ?)') . ' ORDER BY p.name, v.id LIMIT 15'
        );
        $stmt->execute($query === '' ? [] : [$like, $like]);
        $out = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $out[] = [
                'variant_id' => (int) $row['id'], 'name' => (string) $row['name'], 'sku' => (string) $row['sku'], 'options' => $this->storefront->variantLabels((int) $row['id']),
                'price' => (string) $row['price'], 'available' => $this->inventory->available((int) $row['id']),
            ];
        }

        return $out;
    }

    // ---------------------------------------------------------------- create / update / delete

    /** @return array{ok:bool,id:?int,errors:array<string,string>,params:array<string,array<string,scalar>>,values:array<string,mixed>} */
    public function create(array $input, ?int $adminId): array
    {
        $parsed = $this->parse($input, null);
        $values = $parsed['values'];
        $errors = $parsed['errors'];
        $params = $parsed['params'];

        $country = strtoupper((string) ($input['country'] ?? ''));

        if (!IsoCountries::isValid($country)) {
            $errors['country'] = 'error_order_country_invalid';
        }

        $values['country'] = $country;
        $forUser = is_string($input['user_id'] ?? null) && ctype_digit($input['user_id']) && strlen($input['user_id']) <= 18 ? $this->user((int) $input['user_id']) : null;
        $values['user_id'] = $forUser !== null ? (int) $forUser['id'] : null;
        $deliveryId = $this->id($input['delivery_method_id'] ?? null);
        $paymentId = $this->id($input['payment_method_id'] ?? null);
        $values['delivery_method_id'] = $deliveryId > 0 ? (string) $deliveryId : '';
        $values['payment_method_id'] = $paymentId > 0 ? (string) $paymentId : '';
        $method = $deliveryId > 0 ? $this->delivery->find($deliveryId) : null;
        $payment = $paymentId > 0 ? $this->payments->find($paymentId) : null;

        if ($method === null) {
            $errors['delivery_method_id'] = 'error_order_delivery_required';
        }

        if ($payment === null) {
            $errors['payment_method_id'] = 'error_order_payment_required';
        }

        $want = is_string($input['status'] ?? null) ? $input['status'] : '';
        $initial = OrderStatus::initial($payment !== null && $payment['gateway'] !== 'offline');

        if ($want !== '' && !OrderStatus::isValid($want)) {
            $errors['status'] = 'error_order_status_invalid';
        }

        $values['status'] = $want;

        if ($errors !== []) {
            return ['ok' => false, 'id' => null, 'errors' => $errors, 'params' => $params, 'values' => $values];
        }

        try {
            $id = TransactionManager::transaction(function () use ($values, $method, $payment, $country, $initial, $want, $adminId): int {
                StockLock::variants(array_column($values['lines'], 'variant_id'));
                $lines = $this->resolveLines($values['lines']);
                $totals = $this->totals($lines['rows'], Money::cents($values['delivery_cost']), $country, null, $values['user_id'] !== null, $payment['id']);
                $orderId = $this->orders->create([
                    'user_id' => $values['user_id'], 'currency' => $this->currencies->current()->code, 'customer_name' => $values['customer_name'], 'customer_email' => $values['customer_email'],
                    'customer_phone' => $values['customer_phone'], 'country' => $country, 'region' => null, 'shipping_address' => $values['shipping_address'],
                    'subtotal_cents' => $totals['subtotal'], 'delivery_cents' => Money::cents($values['delivery_cost']), 'total_cents' => $totals['total'],
                    'delivery_method_name' => $method['name'], 'payment_method_id' => $payment['id'], 'payment_method_name' => $payment['name'],
                    'lines' => $totals['lines'], 'prices_include_tax' => false, 'comment' => $values['comment'], 'locale' => $this->locale(), 'status' => $initial,
                ], array_map(fn (array $l): array => [
                    'product_id' => $l['product_id'], 'variant_id' => $l['variant_id'], 'sku' => $l['sku'], 'name' => $l['name'],
                    'options' => $l['options'], 'quantity' => $l['quantity'], 'price_cents' => $l['price_cents'],
                ], $lines['rows']));

                foreach ($lines['rows'] as $line) {
                    $this->inventory->reserve($line['variant_id'], $line['quantity'], 'order #' . $orderId, $adminId, 'order:' . $orderId);
                }

                if ($want !== '' && $want !== $initial) {
                    $this->moveStatus($orderId, $initial, $want, $lines['rows'], $adminId);
                }

                return $orderId;
            });
        } catch (StockException $e) {
            return ['ok' => false, 'id' => null, 'errors' => ['lines' => $e->getMessage()], 'params' => ['lines' => $e->params()], 'values' => $values];
        }

        return ['ok' => true, 'id' => $id, 'errors' => [], 'params' => [], 'values' => $values];
    }

    /** @return array{ok:bool,errors:array<string,string>,params:array<string,array<string,scalar>>,values:array<string,mixed>} */
    public function update(int $id, array $input, ?int $adminId): array
    {
        $order = $this->find($id);

        if ($order === null) {
            return ['ok' => false, 'errors' => ['order' => 'error_order_not_found'], 'params' => [], 'values' => []];
        }

        $parsed = $this->parse($input, $order);
        $values = $parsed['values'];
        $errors = $parsed['errors'];
        $params = $parsed['params'];
        $want = is_string($input['status'] ?? null) && $input['status'] !== '' ? $input['status'] : $order['status'];

        if ($want !== $order['status'] && !OrderStatus::canMove($order['status'], $want)) {
            $errors['status'] = 'error_order_status_transition';
        }

        $values['status'] = $want;

        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors, 'params' => $params, 'values' => $values];
        }

        try {
            TransactionManager::transaction(function () use ($id, $values, $want, $adminId): void {
                $pdo = Connection::getInstance();
                $orders = Connection::getQuotedTableName('orders');
                $stmt = $pdo->prepare("SELECT * FROM {$orders} WHERE id = ? FOR UPDATE");
                $stmt->execute([$id]);
                $row = $stmt->fetch(\PDO::FETCH_ASSOC);

                if (!$row) {
                    throw new \RuntimeException('error_order_not_found');
                }

                $current = OrderStatus::normalize((string) $row['status']);

                // somebody else may have moved the order since the form was opened
                if ($want !== $current && !OrderStatus::canMove($current, $want)) {
                    throw new \DomainException('error_order_status_transition');
                }

                $items = $this->items($id);
                StockLock::variants([...array_column($items, 'variant_id'), ...array_column($values['lines'], 'variant_id')]);
                $set = [
                    'customer_name' => $values['customer_name'], 'customer_email' => $values['customer_email'] !== '' ? $values['customer_email'] : null,
                    'customer_phone' => $values['customer_phone'] !== '' ? $values['customer_phone'] : null,
                    'shipping_address' => $values['shipping_address'] !== '' ? $values['shipping_address'] : null, 'comment' => $values['comment'] !== '' ? $values['comment'] : null,
                ];

                if (OrderStatus::editable($current)) {
                    $lines = $this->resolveLines($values['lines'], $items);
                    $this->syncItems($id, $items, $lines['rows'], $adminId);
                    $delivery = Money::cents($values['delivery_cost']);
                    $totals = $this->totals($lines['rows'], $delivery, (string) $row['country'], $row['region'] !== null ? (string) $row['region'] : null, $row['user_id'] !== null, $row['payment_method_id'] !== null ? (int) $row['payment_method_id'] : null, $id, isset($row['postcode']) ? (string) $row['postcode'] : null);
                    $set += [
                        'subtotal' => Money::format($totals['subtotal']), 'delivery_cost' => Money::format($delivery), 'total' => Money::format($totals['total']),
                        'lines_json' => json_encode($totals['lines'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    ];
                    $final = $lines['rows'];
                } else {
                    $final = array_map(fn (array $i): array => ['variant_id' => $i['variant_id'], 'quantity' => $i['quantity']], $items);
                }

                $columns = implode(', ', array_map(fn (string $c): string => "{$c} = ?", array_keys($set)));
                $pdo->prepare("UPDATE {$orders} SET {$columns} WHERE id = ?")->execute([...array_values($set), $id]);

                if ($want !== $current) {
                    $this->moveStatus($id, $current, $want, $final, $adminId);
                }
            });
        } catch (StockException $e) {
            return ['ok' => false, 'errors' => ['lines' => $e->getMessage()], 'params' => ['lines' => $e->params()], 'values' => $values];
        } catch (\DomainException | \RuntimeException $e) {
            return ['ok' => false, 'errors' => [str_contains($e->getMessage(), 'status') ? 'status' : 'order' => $e->getMessage()], 'params' => [], 'values' => $values];
        }

        return ['ok' => true, 'errors' => [], 'params' => [], 'values' => $values];
    }

    /** @return array{ok:bool,error:?string} */
    public function delete(int $id, ?int $adminId): array
    {
        $order = $this->find($id);

        if ($order === null) {
            return ['ok' => false, 'error' => 'error_order_not_found'];
        }

        if (!OrderStatus::deletable($order['status'])) {
            return ['ok' => false, 'error' => 'error_order_delete_shipped'];
        }

        if ($this->hasWaybill($order['shipments'])) {
            return ['ok' => false, 'error' => 'error_order_delete_waybill'];
        }

        TransactionManager::transaction(function () use ($order, $id, $adminId): void {
            StockLock::variants(array_column($order['items'], 'variant_id'));

            // goods of an open order are put back on the shelf; a cancelled or returned order already did it
            if (OrderStatus::stock($order['status']) === 'reserved') {
                foreach ($order['items'] as $item) {
                    $this->inventory->release($item['variant_id'], $item['quantity'], 'order #' . $id . ' deleted', $adminId, 'order:' . $id);
                }
            }

            $table = Connection::getQuotedTableName('orders');
            Connection::getInstance()->prepare("DELETE FROM {$table} WHERE id = ?")->execute([$id]);
        });

        return ['ok' => true, 'error' => null];
    }

    // ---------------------------------------------------------------- inside

    /**
     * The submitted form, cleaned. $order = the order being edited (null = a new one).
     *
     * @return array{values:array<string,mixed>,errors:array<string,string>,params:array<string,array<string,scalar>>}
     */
    private function parse(array $input, ?array $order): array
    {
        $text = fn (string $key, int $max): string => is_string($input[$key] ?? null) ? mb_substr(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $input[$key]) ?? ''), 0, $max + 1) : '';
        $errors = [];
        $params = [];
        $values = [
            'customer_name' => $text('customer_name', self::NAME_MAX), 'customer_email' => $text('customer_email', self::EMAIL_MAX), 'customer_phone' => $text('customer_phone', 40),
            'shipping_address' => str_replace("\r\n", "\n", $text('shipping_address', self::ADDRESS_MAX)), 'comment' => str_replace("\r\n", "\n", $text('comment', self::COMMENT_MAX)),
            'delivery_cost' => is_string($input['delivery_cost'] ?? null) ? str_replace(',', '.', Money::clean($input['delivery_cost'])) : '0',
            'lines' => $this->parseLines($input['lines'] ?? null),
        ];

        if ($values['customer_name'] === '') {
            $errors['customer_name'] = 'error_order_name_required';
        } elseif (mb_strlen($values['customer_name']) > self::NAME_MAX) {
            $errors['customer_name'] = 'error_order_too_long';
            $params['customer_name'] = ['max' => self::NAME_MAX];
        }

        if ($values['customer_email'] !== '' && (!filter_var($values['customer_email'], FILTER_VALIDATE_EMAIL) || strlen($values['customer_email']) > self::EMAIL_MAX)) {
            $errors['customer_email'] = 'error_checkout_email_invalid';
        }

        if ($values['customer_phone'] !== '') {
            $country = $order !== null ? (string) $order['country'] : strtoupper((string) ($input['country'] ?? ''));
            $phone = PhoneMask::normalize($values['customer_phone'], $this->store->phoneMaskFor($country));

            if ($phone === null) {
                $errors['customer_phone'] = 'error_checkout_phone_invalid';
            } else {
                $values['customer_phone'] = $phone;
            }
        }

        foreach (['shipping_address' => self::ADDRESS_MAX, 'comment' => self::COMMENT_MAX] as $field => $max) {
            if (mb_strlen($values[$field]) > $max) {
                $errors[$field] = 'error_order_too_long';
                $params[$field] = ['max' => $max];
            }
        }

        if ($order === null || OrderStatus::editable($order['status'])) {
            if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', $values['delivery_cost'])) {
                $errors['delivery_cost'] = 'error_order_amount_invalid';
            }

            if ($values['lines'] === []) {
                $errors['lines'] = 'error_order_lines_required';
            } elseif (isset($values['lines']['error'])) {
                $errors['lines'] = $values['lines']['error'];
                $params['lines'] = $values['lines']['params'];
                $values['lines'] = $values['lines']['rows'];
            }
        } else {
            $values['lines'] = [];
            $values['delivery_cost'] = (string) $order['delivery_cost'];
        }

        return ['values' => $values, 'errors' => $errors, 'params' => $params];
    }

    /**
     * @return array<int,array{variant_id:int,quantity:int,price:?string}>|array{error:string,params:array,rows:array}
     */
    private function parseLines(mixed $raw): array
    {
        $rows = [];

        foreach (is_array($raw) ? $raw : [] as $line) {
            if (!is_array($line)) {
                continue;
            }

            $variant = $this->id($line['variant_id'] ?? null);
            $quantity = is_string($line['quantity'] ?? null) && ctype_digit(trim($line['quantity'])) ? (int) trim($line['quantity']) : 0;
            $price = is_string($line['price'] ?? null) ? str_replace(',', '.', Money::clean($line['price'])) : '';

            if ($variant < 1) {
                continue;
            }

            if (isset($rows[$variant])) {
                $rows[$variant]['quantity'] += max(0, $quantity);
                continue;
            }

            $rows[$variant] = ['variant_id' => $variant, 'quantity' => $quantity, 'price' => $price !== '' ? $price : null];
        }

        $rows = array_values($rows);

        foreach ($rows as $row) {
            if ($row['quantity'] < 1 || $row['quantity'] > self::MAX_QUANTITY) {
                return ['error' => 'error_order_quantity_invalid', 'params' => ['max' => self::MAX_QUANTITY], 'rows' => $rows];
            }

            if ($row['price'] !== null && !preg_match('/^\d{1,10}(\.\d{1,2})?$/', $row['price'])) {
                return ['error' => 'error_order_amount_invalid', 'params' => [], 'rows' => $rows];
            }
        }

        if (count($rows) > self::MAX_LINES) {
            return ['error' => 'error_order_too_many_lines', 'params' => ['max' => self::MAX_LINES], 'rows' => array_slice($rows, 0, self::MAX_LINES)];
        }

        return $rows;
    }

    /**
     * The lines as they will be stored: a SKU already in the order keeps its name and options, a new one is read from the catalogue.
     * A price that was not typed is the one of the order (or, for a new SKU, the current price of the catalogue).
     *
     * @param array<int,array{variant_id:int,quantity:int,price:?string}> $lines
     * @param array<int,array<string,mixed>> $existing the lines of the order
     * @return array{rows:array<int,array<string,mixed>>}
     */
    private function resolveLines(array $lines, array $existing = []): array
    {
        $byVariant = [];

        foreach ($existing as $item) {
            $byVariant[$item['variant_id']] = $item;
        }

        $new = array_values(array_filter(array_column($lines, 'variant_id'), fn (int $v): bool => !isset($byVariant[$v])));
        $catalogue = $this->catalogue($new);
        $rows = [];

        foreach ($lines as $line) {
            $known = $byVariant[$line['variant_id']] ?? null;

            if ($known !== null) {
                $rows[] = [
                    'product_id' => $known['product_id'], 'variant_id' => $known['variant_id'], 'sku' => $known['sku'], 'name' => $known['name'], 'options' => $known['options'],
                    'quantity' => $line['quantity'], 'price_cents' => Money::cents($line['price'] ?? $known['price']),
                ];
                continue;
            }

            $entry = $catalogue[$line['variant_id']] ?? null;

            if ($entry === null) {
                throw new StockException('error_stock_sku_unknown');
            }

            $rows[] = [
                'product_id' => $entry['product_id'], 'variant_id' => $line['variant_id'], 'sku' => $entry['sku'], 'name' => $entry['name'], 'options' => $this->storefront->variantLabels($line['variant_id']),
                'quantity' => $line['quantity'], 'price_cents' => Money::cents($line['price'] ?? $entry['price']),
            ];
        }

        return ['rows' => $rows];
    }

    /** @return array<int,array{product_id:int,sku:string,name:string,price:string}> */
    private function catalogue(array $variantIds): array
    {
        if ($variantIds === []) {
            return [];
        }

        $variants = Connection::getQuotedTableName('product_variants');
        $products = Connection::getQuotedTableName('products');
        $stmt = Connection::getInstance()->prepare(
            "SELECT v.id, v.product_id, v.sku, v.price, p.name FROM {$variants} v JOIN {$products} p ON p.id = v.product_id
              WHERE v.is_active = 1 AND v.id IN (" . implode(',', array_fill(0, count($variantIds), '?')) . ')'
        );
        $stmt->execute($variantIds);
        $out = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['id']] = ['product_id' => (int) $row['product_id'], 'sku' => (string) $row['sku'], 'name' => (string) $row['name'], 'price' => (string) $row['price']];
        }

        return $out;
    }

    /**
     * Rewrites the lines of an open order and moves the reservation by the difference.
     *
     * @param array<int,array<string,mixed>> $old stored lines
     * @param array<int,array<string,mixed>> $new lines as they must become
     */
    private function syncItems(int $orderId, array $old, array $new, ?int $adminId): void
    {
        $pdo = Connection::getInstance();
        $table = Connection::getQuotedTableName('order_items');
        $oldBy = [];

        foreach ($old as $item) {
            $oldBy[$item['variant_id']] = $item;
        }

        $newBy = [];

        foreach ($new as $line) {
            $newBy[$line['variant_id']] = $line;
        }

        // release first, so that goods taken off one line can go to another
        foreach ($oldBy as $variantId => $item) {
            $left = isset($newBy[$variantId]) ? $newBy[$variantId]['quantity'] : 0;

            if ($left < $item['quantity']) {
                $this->inventory->release($variantId, $item['quantity'] - $left, 'order #' . $orderId . ' edited', $adminId, 'order:' . $orderId);
            }

            if (!isset($newBy[$variantId])) {
                $pdo->prepare("DELETE FROM {$table} WHERE id = ?")->execute([$item['id']]);
            }
        }

        foreach ($newBy as $variantId => $line) {
            $had = $oldBy[$variantId]['quantity'] ?? 0;

            if ($line['quantity'] > $had) {
                $this->inventory->reserve($variantId, $line['quantity'] - $had, 'order #' . $orderId . ' edited', $adminId, 'order:' . $orderId);
            }

            $total = Money::format($line['price_cents'] * $line['quantity']);

            if (isset($oldBy[$variantId])) {
                $pdo->prepare("UPDATE {$table} SET quantity = ?, price = ?, line_total = ? WHERE id = ?")
                    ->execute([$line['quantity'], Money::format($line['price_cents']), $total, $oldBy[$variantId]['id']]);
            } else {
                $pdo->prepare("INSERT INTO {$table} (order_id, product_id, variant_id, sku, name, options_json, quantity, price, line_total) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")->execute([
                    $orderId, $line['product_id'], $variantId, $line['sku'], $line['name'], json_encode($line['options'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    $line['quantity'], Money::format($line['price_cents']), $total,
                ]);
            }
        }
    }

    /**
     * Subtotal, discounts / fees / tax by the rules of checkout, total.
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array{subtotal:int,lines:array,total:int}
     */
    private function totals(array $rows, int $deliveryCents, string $country, ?string $region, bool $loggedIn, ?int $paymentId, ?int $orderId = null, ?string $postcode = null): array
    {
        $subtotal = 0;
        $quantity = 0;
        $taxItems = [];

        foreach ($rows as $row) {
            $amount = $row['price_cents'] * $row['quantity'];
            $subtotal += $amount;
            $quantity += $row['quantity'];
            $taxItems[] = new TaxItem($row['product_id'], $amount, $row['quantity']);
        }

        // The rules decide what the buyer is offered; an administrator may order what a rule would refuse, so only the amounts are taken from them.
        $outcome = $this->pricing->evaluate($subtotal, $quantity, $loggedIn, $country !== '' ? $country : null, null, $paymentId, $region, $taxItems, ['channel' => 'admin', 'order_id' => $orderId, 'variants' => array_map(static fn (array $r): int => (int) ($r['variant_id'] ?? 0), $rows)], $postcode, $deliveryCents);

        return ['subtotal' => $subtotal, 'lines' => $outcome->lines, 'total' => $outcome->totalCents() + $deliveryCents];
    }

    /** The stock follows the status: see OrderStatus. @param array<int,array<string,mixed>> $items */
    private function moveStatus(int $orderId, string $from, string $to, array $items, ?int $adminId): void
    {
        (new OrderStatusMover($this->inventory))->move($orderId, $from, $to, $items, $adminId);
    }

    private function id(mixed $value): int
    {
        return is_string($value) && ctype_digit($value) && strlen($value) <= 9 ? (int) $value : (is_int($value) && $value > 0 ? $value : 0);
    }

    private function locale(): string
    {
        return 'uk';
    }
}
