<?php

namespace App\Delivery\Exceptions;

/** The carrier cannot be reached or answered with a server error: the job is retried later. */
class TemporaryCarrierException extends CarrierException
{
}
