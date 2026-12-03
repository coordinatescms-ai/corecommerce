<?php

namespace App\Tax;

/**
 * Lines of tax for an order: ['name' => text for the receipt, 'rate_bp' => 2000 for 20 %, 'cents' => amount, 'included' => true when the prices already contain it].
 * An included tax is information only: it is inside the prices and does not change the total.
 */
final class TaxResult
{
    /**
     * @param array<int,array{name:string,rate_bp:int,cents:int,included:bool}> $lines
     * @param string|null $reference id of the calculation at the tax service (kept in the order, so the service can be told the order was placed)
     */
    public function __construct(public readonly array $lines = [], public readonly ?string $reference = null)
    {
    }

    /** What is added to the total. */
    public function addedCents(): int
    {
        $sum = 0;

        foreach ($this->lines as $line) {
            if (!$line['included']) {
                $sum += $line['cents'];
            }
        }

        return $sum;
    }
}
