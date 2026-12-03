<?php

namespace App\Checkout;

/** A rule of checkout: when the conditions hold (all of them, or any of them), its actions apply. No conditions = always. */
final class Rule
{
    public const ALL = 'all';
    public const ANY = 'any';

    /**
     * @param Condition[] $conditions
     * @param Action[] $actions
     * @param bool $stop no rule after this one is looked at when this one applied
     */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly int $priority,
        public readonly string $match,
        public readonly array $conditions,
        public readonly array $actions,
        public readonly bool $stop = false,
    ) {
    }

    public function applies(RuleContext $context): bool
    {
        if ($this->conditions === []) {
            return true;
        }

        foreach ($this->conditions as $condition) {
            $ok = $condition->matches($context);

            if ($this->match === self::ANY && $ok) {
                return true;
            }

            if ($this->match !== self::ANY && !$ok) {
                return false;
            }
        }

        return $this->match !== self::ANY;
    }
}
