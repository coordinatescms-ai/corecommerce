<?php

namespace App\Checkout;

/**
 * Evaluates the rules of checkout (tax is not here: it is calculated by TaxService from the tax rates). Pure: no database, no session, no clock — the same input gives the same answer.
 *
 * Order: rules are looked at by priority (then id); a rule that applied with "stop" ends the search.
 * Then the actions of the rules that applied are put together in fixed steps, so the answer does not depend on how rules are ordered:
 *   1. discounts (percent of the subtotal, fixed; together never more than the subtotal),
 *   2. fees (percent of the subtotal after discounts, fixed),
 *   3. minimal order (compared with the subtotal after discounts).
 * Rounding: half up to a cent.
 */
final class RuleEngine
{
    /** @param Rule[] $rules enabled rules, in any order */
    public function evaluate(array $rules, RuleContext $context): Outcome
    {
        usort($rules, fn (Rule $a, Rule $b): int => [$a->priority, $a->id] <=> [$b->priority, $b->id]);

        $matched = [];
        $applied = [];

        foreach ($rules as $rule) {
            if (!$rule->applies($context)) {
                continue;
            }

            $applied[] = $rule->id;

            foreach ($rule->actions as $action) {
                if ($action->isValid()) {
                    $matched[] = [$rule, $action];
                }
            }

            if ($rule->stop) {
                break;
            }
        }

        $subtotal = max(0, $context->subtotalCents);
        $lines = [];
        $discounts = 0;

        foreach ($matched as [$rule, $action]) {
            $cents = match ($action->type) {
                Action::DISCOUNT_PERCENT => self::percent($subtotal, (int) $action->value),
                Action::DISCOUNT_FIXED => (int) $action->value,
                default => null,
            };

            if ($cents === null) {
                continue;
            }

            $cents = min($cents, $subtotal - $discounts);

            if ($cents > 0) {
                $discounts += $cents;
                $lines[] = self::line('discount', $rule, -$cents);
            }
        }

        $base = $subtotal - $discounts;

        foreach ($matched as [$rule, $action]) {
            $cents = match ($action->type) {
                Action::FEE_PERCENT => self::percent($base, (int) $action->value),
                Action::FEE_FIXED => (int) $action->value,
                default => null,
            };

            if ($cents !== null && $cents > 0) {
                $lines[] = self::line('fee', $rule, $cents);
            }
        }

        $hiddenDelivery = [];
        $hiddenPayment = [];
        $free = false;
        $min = 0;

        foreach ($matched as [, $action]) {
            match ($action->type) {
                Action::HIDE_DELIVERY => $hiddenDelivery[(int) $action->value] = true,
                Action::HIDE_PAYMENT => $hiddenPayment[(int) $action->value] = true,
                Action::FREE_DELIVERY => $free = true,
                Action::MIN_ORDER => $min = max($min, (int) $action->value),
                default => null,
            };
        }

        $errors = [];

        if ($min > 0 && $base < $min) {
            $errors[] = ['key' => 'checkout_min_order_error', 'params' => ['amount' => $min]];
        }

        return new Outcome($subtotal, $lines, array_keys($hiddenDelivery), array_keys($hiddenPayment), $free, $errors, $applied);
    }

    /** @return array{type:string,rule:int,label:string,cents:int,included:bool} */
    private static function line(string $type, Rule $rule, int $cents): array
    {
        return ['type' => $type, 'rule' => $rule->id, 'label' => $rule->name, 'cents' => $cents, 'included' => false];
    }

    /** $cents * $basisPoints / 10000, half up. */
    private static function percent(int $cents, int $basisPoints): int
    {
        return self::ratio($cents, $basisPoints, 10000);
    }

    private static function ratio(int $value, int $numerator, int $denominator): int
    {
        return intdiv($value * $numerator * 2 + $denominator, $denominator * 2);
    }
}
