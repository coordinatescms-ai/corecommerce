<?php

namespace App\Checkout;

/**
 * A listener of "checkout.order_created" throws it to refuse the order (for example a promo code whose limit ran out a moment ago).
 * The order's transaction is rolled back and the buyer sees the message of the language file ($key) on the checkout page.
 */
final class CheckoutRejected extends \RuntimeException
{
    /** @param array<string,scalar> $params */
    public function __construct(private string $key, private array $params = [])
    {
        parent::__construct($key);
    }

    public function key(): string
    {
        return $this->key;
    }

    /** @return array<string,scalar> */
    public function params(): array
    {
        return $this->params;
    }
}
