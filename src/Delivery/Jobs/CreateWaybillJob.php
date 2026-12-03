<?php

namespace App\Delivery\Jobs;

use App\Delivery\CarrierRegistry;
use App\Delivery\Dto\ShipmentRequest;
use App\Delivery\Exceptions\PermanentCarrierException;
use App\Delivery\Exceptions\TemporaryCarrierException;
use App\Support\Queue\FailureAwareInterface;
use App\Support\Queue\JobHandlerInterface;
use CoreCommerce\Core\Database\Connection;

/** Background job: creates the waybill of one shipment at its carrier. Idempotent and retried by the queue. */
class CreateWaybillJob implements JobHandlerInterface, FailureAwareInterface
{
    public function __construct(private CarrierRegistry $carriers)
    {
    }

    public function handle(array $payload): void
    {
        $shipment = $this->load((int) ($payload['shipment_id'] ?? 0));

        if ($shipment === null || $shipment['status'] === 'created' || $shipment['status'] === 'not_required') {
            return; // already done (the job was delivered twice) or the order was removed
        }

        $table = Connection::getQuotedTableName('order_shipments');
        $pdo = Connection::getInstance();
        $pdo->prepare("UPDATE {$table} SET attempts = attempts + 1 WHERE id = ?")->execute([$shipment['id']]);

        if (!$this->carriers->has($shipment['carrier'])) {
            // The plugin may only be switched off for a while: retry (the queue gives up after its attempts).
            $this->remember((int) $shipment['id'], 'carrier unavailable');
            throw new \RuntimeException('Carrier "' . $shipment['carrier'] . '" is not available.');
        }

        $destination = json_decode((string) $shipment['destination'], true);
        $request = new ShipmentRequest(
            'order-' . $shipment['order_id'] . '-' . $shipment['id'],
            (int) $shipment['order_id'],
            (string) $shipment['country'],
            is_array($destination) ? $destination : [],
            ['name' => (string) $shipment['recipient_name'], 'phone' => (string) $shipment['recipient_phone'], 'email' => $this->email((int) $shipment['order_id'])],
            (int) $shipment['weight_grams'],
            (int) round((float) $shipment['declared_value'] * 100),
            'Order #' . $shipment['order_id'],
            (string) $shipment['currency'],
            (new \App\Delivery\ParcelItemFactory())->fromOrder((int) $shipment['order_id'])
        );

        try {
            $result = $this->carriers->get($shipment['carrier'])->createShipment($request);
        } catch (TemporaryCarrierException | PermanentCarrierException $e) {
            $this->remember((int) $shipment['id'], $e->getMessage());

            throw $e;
        }

        $pdo->prepare("UPDATE {$table} SET status = 'created', tracking_number = ?, label_url = ?, last_error = NULL WHERE id = ?")
            ->execute([mb_substr($result->trackingNumber, 0, 100), $result->labelUrl !== null ? mb_substr($result->labelUrl, 0, 500) : null, $shipment['id']]);
    }

    public function failed(array $payload, \Throwable $error): void
    {
        $this->remember((int) ($payload['shipment_id'] ?? 0), $error->getMessage(), 'failed');
    }

    private function email(int $orderId): string
    {
        $table = Connection::getQuotedTableName('orders');
        $stmt = Connection::getInstance()->prepare("SELECT customer_email FROM {$table} WHERE id = ?");
        $stmt->execute([$orderId]);

        return (string) ($stmt->fetchColumn() ?: '');
    }

    private function remember(int $id, string $error, ?string $status = null): void
    {
        $table = Connection::getQuotedTableName('order_shipments');
        Connection::getInstance()->prepare("UPDATE {$table} SET last_error = ?" . ($status !== null ? ', status = ?' : '') . ' WHERE id = ?')
            ->execute($status !== null ? [mb_substr($error, 0, 500), $status, $id] : [mb_substr($error, 0, 500), $id]);
    }

    private function load(int $id): ?array
    {
        $table = Connection::getQuotedTableName('order_shipments');
        $stmt = Connection::getInstance()->prepare("SELECT * FROM {$table} WHERE id = ?");
        $stmt->execute([$id]);

        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }
}
