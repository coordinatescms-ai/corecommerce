<?php

namespace App\Tax;

/** One cart line for the tax: what is taxed is $amountCents (the line total after the discounts that belong to it). */
final class TaxItem
{
    public function __construct(
        public readonly int $productId,
        public readonly int $amountCents,
        public readonly int $quantity = 1,
    ) {
    }
}
