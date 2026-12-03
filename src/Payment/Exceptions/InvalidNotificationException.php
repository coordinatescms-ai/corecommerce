<?php

namespace App\Payment\Exceptions;

/** A notification that is not genuine (wrong signature) or not understood. */
class InvalidNotificationException extends \RuntimeException
{
}
