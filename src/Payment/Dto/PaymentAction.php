<?php

namespace App\Payment\Dto;

/**
 * What the buyer's browser must do to pay: GET an address (redirect) or POST a form to it.
 * $externalId: the id the gateway already gave the payment while the action was built (a created session); the core stores it and hands it back to fetchStatus() and refund().
 */
final class PaymentAction
{
    /** @param array<string,string> $fields */
    public function __construct(public readonly string $method, public readonly string $url, public readonly array $fields = [], public readonly ?string $externalId = null)
    {
        if (!in_array($method, ['GET', 'POST'], true) || !preg_match('#^https://#', $url)) {
            throw new \InvalidArgumentException('A payment action needs GET or POST and an https address.');
        }
    }
}
