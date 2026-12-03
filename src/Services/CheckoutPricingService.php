<?php

namespace App\Services;

use App\Checkout\Outcome;
use App\Checkout\RuleContext;
use App\Checkout\RuleEngine;
use App\Tax\TaxAddress;
use App\Tax\TaxItem;
use CoreCommerce\Core\Application;
use CoreCommerce\Core\Hooks\HookService;

/** Asks the rules of checkout and the tax about an order: the one place where the storefront meets the Rules Engine and the Tax service. */
class CheckoutPricingService
{
    private RuleEngine $engine;

    public function __construct(private CheckoutRuleService $rules, private SettingsService $settings, private ?TaxService $taxes = null)
    {
        $this->engine = new RuleEngine();
    }

    /**
     * @param int $subtotalCents the goods, in cents of the shop currency
     * @param string|null $country ISO code; null = the default country of delivery settings (if there is one)
     * @param string|null $region state / province as "US-CA"
     * @param TaxItem[] $taxItems the lines of the cart with their amounts; without them no tax is calculated
     * @param string|null $postcode postal code of the buyer, when checkout asked for it (the tax of some countries depends on it)
     * @param int $shippingCents the delivery the buyer pays, when it is already known: a tax service that taxes the delivery counts it in the same calculation
     * @param array<string,mixed> $context who asks: ['channel' => 'storefront'|'admin', 'order_id' => ?int]. With a channel the filter "checkout.pricing"
     *        is applied (see below); without it the answer is only what the rules and the tax say.
     *
     * Filter checkout.pricing (Outcome $outcome, array $context + subtotal, quantity, country, logged_in, items): a plugin may return a changed Outcome,
     * for example with one more 'discount' line (before the tax is calculated, so the tax follows the discount) or with freeDelivery. A failing listener is skipped.
     * A discount line may carry 'lines' => [index of the cart line => cents]: the tax is then calculated on exactly those lines.
     */
    public function evaluate(
        int $subtotalCents,
        int $quantity,
        bool $loggedIn,
        ?string $country = null,
        ?int $deliveryMethodId = null,
        ?int $paymentMethodId = null,
        ?string $region = null,
        array $taxItems = [],
        array $context = [],
        ?string $postcode = null,
        int $shippingCents = 0,
    ): Outcome {
        $country ??= $this->defaultCountry();
        $outcome = $this->engine->evaluate($this->rules->enabledRules(), new RuleContext($subtotalCents, $quantity, $country, $loggedIn, $deliveryMethodId, $paymentMethodId, $region));

        if (isset($context['channel'])) {
            $outcome = $this->extend($outcome, $context + ['subtotal' => $subtotalCents, 'quantity' => $quantity, 'country' => $country, 'logged_in' => $loggedIn, 'items' => $taxItems]);
        }

        if ($this->taxes === null || $taxItems === []) {
            return $outcome;
        }

        $discounts = 0;

        foreach ($outcome->lines as $line) {
            if ($line['type'] !== 'discount') {
                continue;
            }

            // A discount that knows which lines it fell on ('lines' => [index => cents], e.g. a promo code for one brand) reduces exactly those lines;
            // any other discount is shared over all of them in proportion to the amounts (TaxService).
            if (isset($line['lines']) && is_array($line['lines'])) {
                foreach ($line['lines'] as $index => $cents) {
                    if (isset($taxItems[$index])) {
                        $item = $taxItems[$index];
                        $taxItems[$index] = new TaxItem($item->productId, max(0, $item->amountCents - (int) $cents), $item->quantity);
                    }
                }

                continue;
            }

            $discounts -= $line['cents'];
        }

        // "US-CA" -> the code of the state is what the tax rates use.
        $regionCode = $region !== null && str_contains($region, '-') ? substr($region, 3) : $region;
        $tax = $this->taxes->calculate(new TaxAddress($country, $regionCode, $postcode), $taxItems, $discounts, $shippingCents);
        $lines = [];

        foreach ($tax->lines as $line) {
            $lines[] = ['type' => 'tax', 'rule' => 0, 'label' => $line['name'] . ' ' . rtrim(rtrim(number_format($line['rate_bp'] / 100, 2, '.', ''), '0'), '.') . '%', 'cents' => $line['cents'], 'included' => $line['included']] + ($tax->reference !== null ? ['ref' => $tax->reference] : []);
        }

        return $outcome->withLines($lines);
    }

    private function extend(Outcome $outcome, array $context): Outcome
    {
        try {
            $hooks = Application::getInstance()->make(HookService::class);

            if (!$hooks->has('checkout.pricing')) {
                return $outcome;
            }

            $changed = $hooks->filter('checkout.pricing', $outcome, $context);

            return $changed instanceof Outcome ? $changed : $outcome;
        } catch (\Throwable $e) {
            error_log('Listener of checkout.pricing failed: ' . $e->getMessage());

            return $outcome;
        }
    }

    private function defaultCountry(): ?string
    {
        $code = strtoupper((string) $this->settings->get('delivery.default_country', ''));

        return preg_match('/^[A-Z]{2}$/', $code) ? $code : null;
    }
}
