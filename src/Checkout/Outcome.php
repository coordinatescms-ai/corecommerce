<?php

namespace App\Checkout;

/**
 * The answer of the engine. Lines are what the buyer sees besides the subtotal:
 * ['type' => 'discount'|'fee'|'tax', 'rule' => id, 'label' => rule name, 'cents' => signed amount, 'included' => bool].
 * An included tax is only shown (its cents are inside the subtotal) and does not change the total.
 */
final class Outcome
{
    /**
     * @param array<int,array{type:string,rule:int,label:string,cents:int,included:bool}> $lines
     * @param int[] $hiddenDelivery ids of delivery methods the buyer may not choose
     * @param int[] $hiddenPayment ids of payment methods the buyer may not choose
     * @param array<int,array{key:string,params:array<string,int>}> $errors reasons the order cannot be placed (params in cents)
     * @param int[] $appliedRules ids of the rules that applied, in the order they were looked at
     */
    public function __construct(
        public readonly int $subtotalCents,
        public readonly array $lines,
        public readonly array $hiddenDelivery,
        public readonly array $hiddenPayment,
        public readonly bool $freeDelivery,
        public readonly array $errors,
        public readonly array $appliedRules,
    ) {
    }

    /** The same answer with more lines (the taxes the Tax service found). @param array<int,array{type:string,rule:int,label:string,cents:int,included:bool}> $more */
    public function withLines(array $more): self
    {
        return new self($this->subtotalCents, array_merge($this->lines, $more), $this->hiddenDelivery, $this->hiddenPayment, $this->freeDelivery, $this->errors, $this->appliedRules);
    }

    /** Subtotal plus every line that is added (discounts are negative); delivery is not part of it. */
    public function totalCents(): int
    {
        $total = $this->subtotalCents;

        foreach ($this->lines as $line) {
            if (!$line['included']) {
                $total += $line['cents'];
            }
        }

        return max(0, $total);
    }

    public function canOrder(): bool
    {
        return $this->errors === [];
    }

    public function deliveryAllowed(int $methodId): bool
    {
        return !in_array($methodId, $this->hiddenDelivery, true);
    }

    public function paymentAllowed(int $methodId): bool
    {
        return !in_array($methodId, $this->hiddenPayment, true);
    }
}
