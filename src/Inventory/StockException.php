<?php

namespace App\Inventory;

/** A refused warehouse operation. The message is a translation key, the params fill its :placeholders. */
class StockException extends \RuntimeException
{
    /** @param array<string, scalar> $params */
    public function __construct(string $key, private array $params = [])
    {
        parent::__construct($key);
    }

    /** @return array<string, scalar> */
    public function params(): array
    {
        return $this->params;
    }
}
