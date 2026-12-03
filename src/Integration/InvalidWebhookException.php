<?php

declare(strict_types=1);

namespace App\Integration;

/**
 * The call is refused: a wrong signature, a broken body. It is NOT a fault of the shop, so the sender is told (400 or 401) and the failure counts
 * against the address (a limit protects from guessing). Any other exception is a fault of the shop: the sender gets 500 and repeats the call later.
 */
final class InvalidWebhookException extends \RuntimeException
{
    public function __construct(string $message, private int $status = 400)
    {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->status;
    }
}
