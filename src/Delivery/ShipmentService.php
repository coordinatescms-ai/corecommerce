<?php

namespace App\Delivery;

use App\Delivery\Exceptions\PermanentCarrierException;
use App\Services\DeliveryMethodService;
use App\Services\DeliverySettingsService;
use App\Support\Money;
use App\Support\Queue\DatabaseQueue;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\TransactionManager;

/**
 * Delivery of an order.
 *
 * attach() is called by checkout INSIDE the order's transaction. It never talks to a carrier except for the
 * (cached, fail-safe) price: the waybill is only queued (transactional outbox: the job row commits or rolls back
 * together with the order). So the order is always created, even when the carrier's API is down; a worker creates
 * the waybill later and retries with growing pauses.
 */
class ShipmentService
{
    public const JOB = 'delivery.create_waybill';

    public function __construct(
        private CarrierRegistry $carriers,
        private DeliveryMethodService $methods,
        private DeliverySettingsService $settings,
        private QuoteService $quotes,
        private DatabaseQueue $queue
    ) {
    }

    /**
     * Checks the destination and the price of the chosen method (nothing is stored). $items (optional) are the goods: weight, size and customs data for carriers that use them. Use it for the checkout step,
     * and to learn how much to add to the order total.
     *
     * @return array{ok: bool, errors: array<string,string>, method: ?array, destination: array, quote: ?\App\Delivery\Dto\Quote, charged_cents: int}
     */
    public function prepare(int $methodId, string $country, array $destinationInput, int $declaredCents, int $weightGrams, string $currency, array $items = []): array
    {
        $fail = fn (array $errors): array => ['ok' => false, 'errors' => $errors, 'method' => null, 'destination' => [], 'quote' => null, 'charged_cents' => 0];
        $method = $this->methods->find($methodId);

        if ($method === null || !$method['is_enabled'] || !$method['carrier_available']) {
            return $fail(['method' => 'error_delivery_method_unavailable']);
        }

        $country = strtoupper($country);
        $carrier = $this->carriers->get($method['carrier']);

        if (!$this->settings->isCountryAllowed($country) || ($carrier->countries() !== [] && !in_array($country, $carrier->countries(), true))) {
            return $fail(['country' => 'error_delivery_country_unavailable']);
        }

        $normalized = $carrier instanceof \App\Delivery\Contracts\CountryAwareCarrierInterface
            ? $carrier->normalizeDestinationFor($country, $destinationInput)
            : $carrier->normalizeDestination($destinationInput);

        if ($normalized['errors'] !== []) {
            return $fail($normalized['errors']);
        }

        try {
            $quote = $this->quotes->quote($method, $country, $normalized['data'], $declaredCents, $weightGrams, $currency, $items);
        } catch (PermanentCarrierException $e) {
            return $fail(['method' => 'error_delivery_method_unavailable']);
        }

        return [
            'ok' => true,
            'errors' => [],
            'method' => $method,
            'destination' => $normalized['data'],
            'quote' => $quote,
            // "Include delivery in the total" off: the buyer sees the tariff, but pays nothing for it here.
            'charged_cents' => $this->settings->includeCost() ? $quote->amountCents : 0,
        ];
    }

    /**
     * Stores the shipment of an order and queues its waybill. Call inside the order's transaction.
     *
     * @param array $prepared result of prepare() with ok = true
     * @param array $recipient ['name' => ..., 'phone' => ...]
     * @return int shipment id
     */
    public function attach(int $orderId, array $prepared, string $country, array $recipient, int $weightGrams, int $declaredCents, string $currency): int
    {
        if (!$prepared['ok']) {
            throw new \InvalidArgumentException('The delivery was not prepared successfully.');
        }

        $method = $prepared['method'];
        $needsWaybill = $this->carriers->get($method['carrier'])->createsShipments();
        $table = Connection::getQuotedTableName('order_shipments');

        return TransactionManager::transaction(function () use ($orderId, $prepared, $country, $recipient, $weightGrams, $declaredCents, $currency, $method, $needsWaybill, $table): int {
            $pdo = Connection::getInstance();
            $pdo->prepare("INSERT INTO {$table} (order_id, method_id, carrier, method_name, country, destination, recipient_name, recipient_phone, weight_grams, declared_value, cost, charged, currency, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")->execute([
                $orderId, $method['id'], $method['carrier'], $method['name'], strtoupper($country),
                json_encode($prepared['destination'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                mb_substr((string) ($recipient['name'] ?? ''), 0, 150), mb_substr((string) ($recipient['phone'] ?? ''), 0, 40),
                max(0, $weightGrams), Money::format($declaredCents), Money::format($prepared['quote']->amountCents), Money::format($prepared['charged_cents']),
                $currency, $needsWaybill ? 'pending' : 'not_required',
            ]);
            $id = (int) $pdo->lastInsertId();

            if ($needsWaybill) {
                $this->queue->push(self::JOB, ['shipment_id' => $id]);
            }

            return $id;
        });
    }

    /** Puts a failed shipment back into the queue (the "Retry" action of the order page). */
    public function retry(int $shipmentId): bool
    {
        $table = Connection::getQuotedTableName('order_shipments');
        $stmt = Connection::getInstance()->prepare("UPDATE {$table} SET status = 'pending', last_error = NULL WHERE id = ? AND status = 'failed'");
        $stmt->execute([$shipmentId]);

        if ($stmt->rowCount() !== 1) {
            return false;
        }

        $this->queue->push(self::JOB, ['shipment_id' => $shipmentId]);

        return true;
    }

    /** @return array<string,mixed>|null */
    public function find(int $shipmentId): ?array
    {
        $table = Connection::getQuotedTableName('order_shipments');
        $stmt = Connection::getInstance()->prepare("SELECT * FROM {$table} WHERE id = ?");
        $stmt->execute([$shipmentId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        $destination = json_decode((string) $row['destination'], true);
        $row['destination'] = is_array($destination) ? $destination : [];

        return $row;
    }
}
