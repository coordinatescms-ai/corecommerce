<?php

namespace App\Delivery\Contracts;

use App\Delivery\Dto\LabelContent;
use App\Delivery\Exceptions\TemporaryCarrierException;

/**
 * Optional: a carrier that can produce the printable waybill. The file is fetched on the server (the API key never reaches the browser)
 * and given to the administrator by the core.
 */
interface LabelProviderInterface
{
    /**
     * @throws TemporaryCarrierException the service is unreachable right now
     * @throws \App\Delivery\Exceptions\PermanentCarrierException the carrier refuses to give the label
     */
    public function fetchLabel(string $trackingNumber): LabelContent;
}
