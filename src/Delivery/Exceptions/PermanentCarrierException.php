<?php

namespace App\Delivery\Exceptions;

use App\Support\Queue\UnrecoverableJobInterface;

/** The carrier rejected the data: retrying cannot help, the shipment needs a human. */
class PermanentCarrierException extends CarrierException implements UnrecoverableJobInterface
{
}
