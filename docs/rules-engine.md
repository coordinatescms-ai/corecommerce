# Rules engine

CoreCommerce has two rule systems. They share a name but solve different problems.

| | Where | For |
|---|---|---|
| **Checkout rules** | `src/Checkout`, `src/Services/CheckoutRuleService.php` | The administrator configures discounts, fees, minimum order, free delivery and hidden delivery or payment methods. No code. |
| **Generic rules engine** | Framework, `CoreCommerce\Core\Rules` | A small library for developers: named sets of conditions evaluated against an array. |

## Checkout rules

The administrator manages them in the admin panel under **Settings → Checkout** (`/admin/settings/checkout`), which also has a test form to try a rule against a sample cart.

### Rule

| Field | Meaning |
|---|---|
| Name | Up to 150 characters, can be translated per language. It is shown to the buyer on the discount or fee line. |
| Priority | Integer 0 to 9999. Lower is evaluated first (ties by id). |
| Match | `all` conditions must hold, or `any` of them. A rule without conditions always applies. |
| Stop after | When this rule applies, later rules are not looked at. |
| Enabled | Disabled rules are ignored. |
| Conditions | Up to 10 |
| Actions | Up to 10 |

### Conditions

| Field | Operators | Value |
|---|---|---|
| `subtotal` | `gte`, `gt`, `lte`, `lt`, `eq` | Cart subtotal |
| `quantity` | `gte`, `gt`, `lte`, `lt`, `eq` | Number of items |
| `country` | `in`, `not_in` | List of ISO country codes (`UA, PL`) |
| `region` | `in`, `not_in` | List of regions as `US-CA` |
| `customer` | `is` | `guest` or `user` (signed in) |
| `delivery_method` | `is`, `is_not` | Delivery method id |
| `payment_method` | `is`, `is_not` | Payment method id |

A condition about something the buyer has not chosen yet (country, region, delivery, payment) never matches.

### Actions

| Action | Value | Effect |
|---|---|---|
| `discount_percent` | Percent | Discount from the subtotal |
| `discount_fixed` | Amount | Fixed discount |
| `fee_percent` | Percent | Fee on the subtotal after discounts |
| `fee_fixed` | Amount | Fixed fee |
| `min_order` | Amount | The order cannot be placed below this amount |
| `free_delivery` | none | Delivery is free |
| `hide_delivery` | Delivery method | The method is not offered |
| `hide_payment` | Payment method | The method is not offered |

Internally amounts are integer cents of the shop currency and percentages are basis points (`1050` = 10.50 %). The admin form takes normal numbers (`49.90`, `10.5`).

### Evaluation order

`RuleEngine::evaluate(array $rules, RuleContext $context): Outcome` is a pure function: no database, session or clock. The same input gives the same answer.

1. Rules are sorted by priority, then id.
2. A rule that applies contributes its valid actions. If it has **Stop after**, the search ends.
3. Actions are combined in fixed steps, so the result does not depend on how the rules are written:
   1. Discounts, percent of the subtotal or fixed. Together they never exceed the subtotal.
   2. Fees, percent of the subtotal after discounts, or fixed.
   3. Minimum order, compared with the subtotal after discounts. If it is not reached, `Outcome` carries an error and the order cannot be placed.
4. Percentages are rounded half up to a cent.

Tax is not part of this engine. `TaxService` calculates it from the tax rates and adds tax lines to the `Outcome`.

### Outcome

`Outcome` holds the subtotal, the `lines` the buyer sees (type `discount`, `fee` or `tax`, signed cents, a flag if a tax is already included in prices), hidden delivery and payment ids, the free delivery flag, errors and the ids of applied rules. Useful methods: `totalCents()`, `canOrder()`, `deliveryAllowed($id)`, `paymentAllowed($id)`, `withLines(array)`.

### Extending checkout from code

Do not edit the engine. Use the `checkout.pricing` filter to add lines (for example a promo code discount) and the `checkout.order_created` action to react to a placed order. See [Hooks and slots](hooks-and-slots.md).

## Generic rules engine (framework)

```php
use CoreCommerce\Core\Rules\RuleEvaluator;
use CoreCommerce\Core\Rules\RulesEngine;

$engine = new RulesEngine(new RuleEvaluator());

$engine->addRuleSet('vip', [
    ['condition' => 'customer.orders', 'operator' => '>=', 'value' => 10],
    ['condition' => 'customer.country', 'operator' => 'in', 'value' => ['DE', 'FR']],
]);

$engine->evaluate('vip', ['customer' => ['orders' => 12, 'country' => 'DE']]);     // all rules: true
$engine->evaluateAny('vip', ['customer' => ['orders' => 1, 'country' => 'DE']]);   // any rule: true
```

A rule is `['condition' => path, 'operator' => op, 'value' => expected]`. The path uses dots to read nested values from the context array. A missing path gives `null`. A rule without `condition` is true.

Operators: `==`, `===`, `!=`, `!==`, `>`, `>=`, `<`, `<=`, `in`, `not_in`, `contains`, `starts_with`, `ends_with`, `regex`, `is_null`, `is_not_null`, `is_empty`, `is_not_empty`, `between` (value `[min, max]`). An unknown operator is false.

Other methods: `getRuleSet`, `hasRuleSet`, `removeRuleSet`, `addRule`, `evaluateWithOperator($set, 'AND'|'OR', $context)`, `loadFromConfig`, `clear`.

Important behaviour: evaluating a rule set that does not exist returns `true`, and so does an empty rule set.

### Groups

`addRuleGroup($set, $rules, 'AND'|'OR')` adds a nested group. Groups can contain groups (up to 10 levels):

```php
$engine->addRuleGroup('discount', [
    ['condition' => 'customer.orders', 'operator' => '>=', 'value' => 10],
    ['condition' => 'customer.country', 'operator' => 'in', 'value' => ['DE', 'FR']],
], 'OR');
```

A malformed group (unknown operator, no `rules` list, nesting deeper than 10) evaluates to `false`, so a mistake never lets anything through.

Never pass a user-supplied pattern to the `regex` operator.
