<?php

namespace App\Support;

use App\Cart\CartStore;

/** What the header shows about the cart: the number of units. Read at render time (Twig global "cart_summary"). */
class CartSummary
{
    public function __construct(private CartStore $store)
    {
    }

    public function count(): int
    {
        return $this->store->count();
    }
}
