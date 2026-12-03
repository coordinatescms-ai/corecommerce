<?php

namespace App\Delivery;

use App\Delivery\Contracts\LabelProviderInterface;
use App\Delivery\Contracts\TrackingProviderInterface;
use App\Delivery\Dto\LabelContent;
use App\Delivery\Dto\TrackingInfo;
use App\Delivery\Dto\TrackingQuery;
use App\Delivery\Exceptions\CarrierException;
use App\Delivery\Exceptions\PermanentCarrierException;
use App\Delivery\Exceptions\TemporaryCarrierException;
use App\Services\DeliverySettingsService;
use App\Orders\OrderStatusMover;
use CoreCommerce\Core\Database\Connection;

/**
 * Follows the waybills. The core knows nothing about a particular carrier: it asks the plugin (TrackingProviderInterface) in the
 * common language of TrackingStatus, stores the answer and, when the shop allows it ("delivery.auto_order_status"), moves the order forward.
 *
 * - Only waybills that exist (status "created") and are not final yet are asked, the oldest check first.
 * - A temporary failure of a carrier changes nothing and does not stop the other carriers.
 * - The order is only ever moved FORWARD (shipped -> delivered); a "returned" parcel is the only way back, and a finished order is never touched.
 */
class TrackingService
{
    public const DUE_MINUTES = 10;
    public const MAX_BATCH_TOTAL = 200;

    public function __construct(
        private CarrierRegistry $carriers,
        private DeliverySettingsService $settings,
        private OrderStatusMover $orders
    ) {
    }

    /** Whether the carrier of the shipment can be asked / can print. */
    public function canTrack(string $carrierCode): bool
    {
        return $this->carriers->has($carrierCode) && $this->carriers->get($carrierCode) instanceof TrackingProviderInterface;
    }

    public function canPrint(string $carrierCode): bool
    {
        return $this->carriers->has($carrierCode) && $this->carriers->get($carrierCode) instanceof LabelProviderInterface;
    }

    /**
     * All waybills that are due (cron, and the "Sync waybills" button).
     *
     * @param bool $force ignore the pause between two checks
     * @return array{checked:int,changed:int,errors:int,skipped:int}
     */
    public function syncDue(int $limit = 100, bool $force = false): array
    {
        $limit = max(1, min($limit, self::MAX_BATCH_TOTAL));
        $table = Connection::getQuotedTableName('order_shipments');
        $pause = (int) self::DUE_MINUTES;
        $due = $force ? '' : "AND (status_checked_at IS NULL OR status_checked_at < (NOW() - INTERVAL {$pause} MINUTE))";

        $rows = Connection::getInstance()->query(
            "SELECT id, order_id, carrier, tracking_number, recipient_phone, delivery_status FROM {$table}
             WHERE status = 'created' AND tracking_number IS NOT NULL AND tracking_number <> ''
               AND (delivery_status IS NULL OR delivery_status NOT IN ('delivered', 'returned', 'cancelled')) {$due}
             ORDER BY status_checked_at IS NOT NULL, status_checked_at ASC, id ASC LIMIT {$limit}"
        )->fetchAll(\PDO::FETCH_ASSOC);

        return $this->sync($rows);
    }

    /**
     * One order (the button on the order page); ignores the pause.
     *
     * @return array{checked:int,changed:int,errors:int,skipped:int}
     */
    public function syncOrder(int $orderId): array
    {
        return $this->sync($this->rows('order_id = ?', [$orderId]));
    }

    /** @return array{checked:int,changed:int,errors:int,skipped:int} */
    public function syncShipment(int $orderId, int $shipmentId): array
    {
        return $this->sync($this->rows('id = ? AND order_id = ?', [$shipmentId, $orderId]));
    }

    /**
     * The printable waybill of a shipment of the order.
     *
     * @throws CarrierException
     * @throws \OutOfBoundsException the shipment has no printable waybill
     */
    public function label(int $orderId, int $shipmentId): LabelContent
    {
        $rows = $this->rows('id = ? AND order_id = ?', [$shipmentId, $orderId]);
        $row = $rows[0] ?? null;

        if ($row === null || !$this->canPrint((string) $row['carrier'])) {
            throw new \OutOfBoundsException('No printable waybill.');
        }

        try {
            return $this->carriers->get((string) $row['carrier'])->fetchLabel((string) $row['tracking_number']);
        } catch (\InvalidArgumentException $e) {
            // The plugin handed over something that is not a safe file.
            throw new PermanentCarrierException('The carrier returned an unusable label: ' . $e->getMessage(), 0, $e);
        }
    }

    // ---------------------------------------------------------------- inside

    /** @return array<int,array<string,mixed>> */
    private function rows(string $where, array $params): array
    {
        $table = Connection::getQuotedTableName('order_shipments');
        $stmt = Connection::getInstance()->prepare(
            "SELECT id, order_id, carrier, tracking_number, recipient_phone, delivery_status FROM {$table}
             WHERE {$where} AND status = 'created' AND tracking_number IS NOT NULL AND tracking_number <> '' ORDER BY id"
        );
        $stmt->execute($params);

        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @return array{checked:int,changed:int,errors:int,skipped:int}
     */
    private function sync(array $rows): array
    {
        $stats = ['checked' => 0, 'changed' => 0, 'errors' => 0, 'skipped' => 0];
        $byCarrier = [];

        foreach ($rows as $row) {
            if ($this->canTrack((string) $row['carrier'])) {
                $byCarrier[(string) $row['carrier']][] = $row;
            } else {
                $stats['skipped']++;
            }
        }

        foreach ($byCarrier as $code => $shipments) {
            /** @var TrackingProviderInterface $carrier */
            $carrier = $this->carriers->get($code);
            $size = max(1, min($carrier->trackingBatchSize(), 100));

            foreach (array_chunk($shipments, $size) as $batch) {
                $queries = array_map(fn (array $s): TrackingQuery => new TrackingQuery((string) $s['tracking_number'], (string) $s['recipient_phone'], 'shipment-' . $s['id']), $batch);

                try {
                    $answers = $carrier->fetchTracking($queries);
                } catch (TemporaryCarrierException $e) {
                    $stats['errors'] += count($batch);
                    error_log('Tracking of "' . $code . '" failed: ' . $e->getMessage());
                    continue 2; // the other carriers are asked anyway; this one is tried again later
                } catch (CarrierException | \Throwable $e) {
                    $stats['errors'] += count($batch);
                    error_log('Tracking of "' . $code . '" refused: ' . $e->getMessage());
                    continue;
                }

                foreach ($batch as $shipment) {
                    $info = $answers[(string) $shipment['tracking_number']] ?? null;

                    if (!$info instanceof TrackingInfo) {
                        $stats['skipped']++;
                        continue;
                    }

                    $stats['checked']++;
                    $stats['changed'] += $this->apply($shipment, $info) ? 1 : 0;
                }
            }
        }

        return $stats;
    }

    /** @param array<string,mixed> $shipment @return bool true when the status changed */
    private function apply(array $shipment, TrackingInfo $info): bool
    {
        $table = Connection::getQuotedTableName('order_shipments');
        $changed = (string) $shipment['delivery_status'] !== $info->status;
        $pdo = Connection::getInstance();

        $pdo->prepare(
            "UPDATE {$table} SET delivery_status = ?, delivery_status_text = ?, status_checked_at = NOW()"
            . ($changed ? ', status_changed_at = NOW()' : '') . ' WHERE id = ?'
        )->execute([$info->status, $info->text !== '' ? $info->text : null, $shipment['id']]);

        if ($changed && $this->settings->autoOrderStatus()) {
            try {
                $this->orders->followDelivery((int) $shipment['order_id'], $info->status);
            } catch (\Throwable $e) {
                error_log('Order #' . $shipment['order_id'] . ' was not moved after the delivery status: ' . $e->getMessage());
            }
        }

        return $changed;
    }
}
