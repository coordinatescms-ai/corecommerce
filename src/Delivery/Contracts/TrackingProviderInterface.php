<?php

namespace App\Delivery\Contracts;

use App\Delivery\Dto\TrackingInfo;
use App\Delivery\Dto\TrackingQuery;
use App\Delivery\Exceptions\TemporaryCarrierException;

/**
 * Optional (Interface Segregation): a carrier that can tell where a waybill is.
 * The plugin translates the statuses of its service into App\Delivery\TrackingStatus; the core does the rest
 * (polling, saving, showing, moving the order when the shop allows it).
 */
interface TrackingProviderInterface
{
    /** How many waybills one call can ask about (the core sends them in batches). */
    public function trackingBatchSize(): int;

    /**
     * @param TrackingQuery[] $queries at most trackingBatchSize() items
     * @return array<string,TrackingInfo> tracking number => answer; numbers the carrier did not answer for may be left out
     *
     * @throws TemporaryCarrierException the service is unreachable right now (the core tries again later)
     */
    public function fetchTracking(array $queries): array;
}
