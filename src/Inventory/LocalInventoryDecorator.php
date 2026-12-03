<?php

declare(strict_types=1);

namespace App\Inventory;

/**
 * The starting point of an adapter in which the shop stays the master: every method calls the local warehouse, a subclass overrides only what
 * it needs (usually nothing: it mirrors the changes through EventRelay) and sets its own driver() code.
 */
abstract class LocalInventoryDecorator implements InventoryProviderInterface
{
    public function __construct(protected InventoryProviderInterface $inner)
    {
    }

    abstract public function driver(): string;

    public function capabilities(): array
    {
        return $this->inner->capabilities();
    }

    public function available(int $variantId): int
    {
        return $this->inner->available($variantId);
    }

    public function onHand(int $variantId): int
    {
        return $this->inner->onHand($variantId);
    }

    public function reserved(int $variantId): int
    {
        return $this->inner->reserved($variantId);
    }

    public function onHandAt(int $variantId, int $locationId): int
    {
        return $this->inner->onHandAt($variantId, $locationId);
    }

    public function setQuantity(int $variantId, int $quantity): void
    {
        $this->inner->setQuantity($variantId, $quantity);
    }

    public function totalForProduct(int $productId): int
    {
        return $this->inner->totalForProduct($productId);
    }

    public function receive(int $variantId, int $quantity, ?string $comment = null, ?int $userId = null, ?string $reference = null, ?int $locationId = null): void
    {
        $this->inner->receive($variantId, $quantity, $comment, $userId, $reference, $locationId);
    }

    public function writeOff(int $variantId, int $quantity, ?string $comment = null, ?int $userId = null, ?string $reference = null, ?int $locationId = null): void
    {
        $this->inner->writeOff($variantId, $quantity, $comment, $userId, $reference, $locationId);
    }

    public function correct(int $variantId, int $quantity, ?string $comment = null, ?int $userId = null, ?string $reference = null, ?int $locationId = null): void
    {
        $this->inner->correct($variantId, $quantity, $comment, $userId, $reference, $locationId);
    }

    public function reserve(int $variantId, int $quantity, ?string $comment = null, ?int $userId = null, ?string $reference = null): void
    {
        $this->inner->reserve($variantId, $quantity, $comment, $userId, $reference);
    }

    public function release(int $variantId, int $quantity, ?string $comment = null, ?int $userId = null, ?string $reference = null): void
    {
        $this->inner->release($variantId, $quantity, $comment, $userId, $reference);
    }

    public function sell(int $variantId, int $quantity, ?string $comment = null, ?int $userId = null, ?string $reference = null, ?int $locationId = null): void
    {
        $this->inner->sell($variantId, $quantity, $comment, $userId, $reference, $locationId);
    }

    public function transfer(int $variantId, int $quantity, int $fromLocationId, int $toLocationId, ?string $comment = null, ?int $userId = null, ?string $reference = null): void
    {
        $this->inner->transfer($variantId, $quantity, $fromLocationId, $toLocationId, $comment, $userId, $reference);
    }
}
