<?php

namespace App\Payment\Exceptions;

/** A genuine notification that says nothing about a payment of the shop (another event type, another mode): the core answers 200 and changes nothing, so the gateway does not retry it. */
class IgnoredNotificationException extends \RuntimeException
{
}
