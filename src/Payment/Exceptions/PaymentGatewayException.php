<?php

namespace App\Payment\Exceptions;

/** A gateway could not do what was asked (not configured, refused, unreachable). The message is for the log, not for the buyer. */
class PaymentGatewayException extends \RuntimeException
{
}
