<?php

declare(strict_types=1);

namespace App\Services;

use App\Translation\CatalogTranslator;
use App\Translation\TranslationSchema;
use App\Cart\CartRepository;
use App\Checkout\CheckoutRejected;
use App\Checkout\Outcome;
use App\Inventory\StockLock;
use App\Orders\OrderStatus;
use App\Delivery\CarrierRegistry;
use App\Delivery\IsoCountries;
use App\Delivery\ShipmentService;
use App\Inventory\InventoryProviderInterface;
use App\Inventory\StockException;
use App\Support\Money;
use App\Support\PhoneMask;
use App\Support\StoreInfo;
use App\Tax\RegionCatalog;
use App\Tax\TaxItem;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\TransactionManager;

/**
 * Checkout: checks the cart against the shop (prices, stock), asks the rules and the tax for the amounts, prepares the delivery, and places the order.
 * Nothing the browser sends about money is trusted: prices come from the database, amounts from the Rules Engine, the tariff from the carrier.
 * evaluate() is used both for the live summary on the page (lenient) and for placing the order (strict).
 */
class CheckoutService
{
    public const NAME_MAX = 150;
    public const EMAIL_MAX = 190;
    public const COMMENT_MAX = 1000;
    public const ADDRESS_MAX = 500;

    public function __construct(
        private CheckoutPricingService $pricing,
        private DeliveryMethodService $delivery,
        private PaymentMethodService $payments,
        private DeliverySettingsService $deliverySettings,
        private ShipmentService $shipments,
        private CarrierRegistry $carriers,
        private InventoryProviderInterface $inventory,
        private CartPriceService $prices,
        private CurrencyService $currencies,
        private TaxSettingsService $tax,
        private TaxRateService $rates,
        private OrderService $orders,
        private CheckoutCountryService $countries,
        private StoreInfo $store,
        private CartRepository $carts,
        private \App\Payment\GatewayRegistry $gateways,
        private ?CatalogTranslator $catalog = null,
    ) {
    }

    /**
     * Cleans what the form sent. Unknown keys are dropped, strings are trimmed.
     *
     * @return array{name:string,email:string,phone:string,country:string,region:string,postcode:string,address:string,delivery:int,payment:int,destination:array<string,string>,comment:string}
     */
    public function input(array $post): array
    {
        $text = fn (string $key): string => is_string($post[$key] ?? null) ? trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $post[$key]) ?? '') : '';
        $id = fn (string $key): int => is_string($post[$key] ?? null) && ctype_digit($post[$key]) && strlen($post[$key]) <= 9 ? (int) $post[$key] : 0;
        $destination = [];

        foreach (is_array($post['dest'] ?? null) ? $post['dest'] : [] as $key => $value) {
            if (is_string($key) && is_string($value) && preg_match('/^[a-z0-9_]{1,50}$/', $key)) {
                $destination[$key] = $value;
            }
        }

        return [
            'name' => $text('name'), 'email' => $text('email'), 'phone' => $text('phone'),
            'country' => strtoupper($text('country')), 'region' => strtoupper($text('region')), 'postcode' => strtoupper($text('postcode')),
            'address' => str_replace("\r\n", "\n", is_string($post['address'] ?? null) ? trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $post['address']) ?? '') : ''),
            'delivery' => $id('delivery'), 'payment' => $id('payment'), 'destination' => $destination,
            'comment' => str_replace("\r\n", "\n", is_string($post['comment'] ?? null) ? trim(str_replace("\0", '', $post['comment'])) : ''),
        ];
    }

    /**
     * The cart lines as the shop sees them now: the current price, the free stock, and a problem key when the line cannot be sold as it is.
     *
     * @return array<int,array{product_id:int,variant_id:int,sku:?string,name:string,options:array,quantity:int,price_cents:int,available:int,problem:?string}>
     */
    public function lines(array $cart): array
    {
        $items = is_array($cart['items'] ?? null) ? $cart['items'] : [];
        $prices = $this->prices->prices(array_map(fn (array $i): int => (int) ($i['variant_id'] ?? 0), $items));
        $lines = [];

        foreach ($items as $item) {
            $variantId = (int) ($item['variant_id'] ?? 0);
            $quantity = max(1, (int) ($item['quantity'] ?? 1));
            $price = $prices[$variantId] ?? null;
            $available = $price !== null ? $this->inventory->available($variantId) : 0;
            $problem = null;

            if ($price === null) {
                $problem = 'checkout_item_gone';
            } elseif ($available < $quantity) {
                $problem = $available < 1 ? 'checkout_item_sold_out' : 'checkout_item_stock';
            }

            $lines[] = [
                'product_id' => (int) ($item['product']['id'] ?? 0), 'variant_id' => $variantId, 'sku' => isset($item['sku']) ? (string) $item['sku'] : null,
                'name' => (string) ($item['product']['name'] ?? ''), 'options' => is_array($item['options'] ?? null) ? array_values($item['options']) : [],
                'quantity' => $quantity, 'price_cents' => $price !== null ? Money::cents($price) : 0, 'available' => $available, 'problem' => $problem,
            ];
        }

        return $lines;
    }

    /**
     * Everything the page and the order need, calculated from the cart and the buyer's choices.
     *
     * @param bool $strict true when placing the order: contact data and every choice are required
     * @return array{
     *   lines: array, subtotal_cents: int, quantity: int, outcome: ?Outcome, errors: array<string,string>, params: array<string,array>,
     *   problems: array<int,array{key:string,params:array}>, delivery_cents: ?int, delivery_tariff_cents: ?int, prepared: ?array, method: ?array, payment: ?array,
     *   total_cents: int, region: ?string, weight_grams: int, input: array
     * }
     */
    public function evaluate(array $cart, array $input, bool $loggedIn, bool $strict): array
    {
        $input = $this->applyCountryPolicy($input);
        $lines = $this->lines($cart);
        $errors = [];
        $params = [];
        $problems = [];
        $subtotal = 0;
        $quantity = 0;
        $taxItems = [];

        foreach ($lines as $line) {
            $amount = $line['price_cents'] * $line['quantity'];
            $subtotal += $amount;
            $quantity += $line['quantity'];
            $taxItems[] = new TaxItem($line['product_id'], $amount, $line['quantity']);

            if ($line['problem'] !== null) {
                $problems[] = ['key' => $line['problem'], 'params' => ['name' => $line['name'], 'available' => $line['available']]];
            }
        }

        if ($lines === []) {
            $problems[] = ['key' => 'checkout_cart_empty', 'params' => []];
        }

        if ($strict) {
            $this->checkContact($input, $errors);
        }

        $country = $input['country'];
        $region = null;
        $postcode = null;

        if ($country === '') {
            if ($strict) {
                $errors['country'] = 'error_checkout_country_required';
            }
        } elseif (!IsoCountries::isValid($country) || !$this->deliverySettings->isCountryAllowed($country)) {
            $errors['country'] = 'error_delivery_country_unavailable';
            $country = '';
        } else {
            $region = $this->checkRegion($country, $input['region'], $strict, $errors);
            $postcode = $this->checkPostcode($country, $input['postcode'], $strict, $errors);
        }

        $outcome = null;
        $method = $payment = $prepared = null;
        $deliveryCents = $tariff = null;

        if ($lines !== [] && $country !== '') {
            $price = fn (int $shippingCents = 0): Outcome => $this->pricing->evaluate($subtotal, $quantity, $loggedIn, $country, $input['delivery'] ?: null, $input['payment'] ?: null, $region, $taxItems, ['channel' => 'storefront', 'variants' => array_map(static fn (array $l): int => (int) $l['variant_id'], $lines)], $postcode, $shippingCents);
            $outcome = $price();

            foreach ($outcome->errors as $error) {
                $problems[] = ['key' => $error['key'], 'params' => ['amount' => $this->currencies->current()->format($error['params']['amount'] / 100)]];
            }
        }

        $weight = $this->weightGrams($lines);

        if ($input['delivery'] > 0 && $outcome !== null) {
            $method = $this->delivery->find($input['delivery']);

            if ($method === null || !$method['is_enabled'] || !$method['carrier_available'] || !$outcome->deliveryAllowed($method['id'])) {
                $errors['delivery'] = 'error_delivery_method_unavailable';
                $method = null;
            } else {
                $prepared = $this->shipments->prepare($method['id'], $country, $input['destination'], $subtotal, $weight, $this->currencies->current()->code, (new \App\Delivery\ParcelItemFactory())->fromLines($lines));

                if (!$prepared['ok']) {
                    foreach ($prepared['errors'] as $field => $key) {
                        $errors[in_array($field, ['method', 'country'], true) ? 'delivery' : 'dest_' . $field] = $key;
                    }

                    // The carrier's tariff cannot be known for an incomplete address: the page shows the price once it is complete.
                    $prepared = null;
                } else {
                    $tariff = $prepared['quote']->amountCents;
                    $deliveryCents = $outcome->freeDelivery ? 0 : $prepared['charged_cents'];
                    $prepared['charged_cents'] = $deliveryCents;

                    // A tax service that taxes the delivery counts it together with the goods (one calculation): the price is asked again now that the delivery is known.
                    if ($deliveryCents > 0 && isset($price) && $this->tax->providerTaxesShipping()) {
                        $outcome = $price($deliveryCents);
                    }
                }
            }
        } elseif ($strict) {
            $errors['delivery'] = 'error_checkout_delivery_required';
        }

        // The typed address is optional when the chosen method collects the destination itself (see addressRequired).
        if (mb_strlen($input['address']) > self::ADDRESS_MAX) {
            $errors['address'] = 'error_checkout_too_long';
        } elseif ($strict && $input['address'] === '' && $this->addressRequired($method)) {
            $errors['address'] = 'error_checkout_address_required';
        }

        if ($input['payment'] > 0 && $outcome !== null) {
            $payment = $this->payments->find($input['payment']);

            if ($payment === null || !$payment['is_enabled'] || !$this->payments->usable($payment, $this->currencies->current()->code) || !$outcome->paymentAllowed($payment['id'])) {
                $errors['payment'] = 'error_checkout_payment_unavailable';
                $payment = null;
            }
        } elseif ($strict) {
            $errors['payment'] = 'error_checkout_payment_required';
        }

        $total = ($outcome?->totalCents() ?? $subtotal) + ($deliveryCents ?? 0);

        return [
            'lines' => $lines, 'subtotal_cents' => $subtotal, 'quantity' => $quantity, 'outcome' => $outcome, 'errors' => $errors, 'params' => $params,
            'problems' => $problems, 'delivery_cents' => $deliveryCents, 'delivery_tariff_cents' => $tariff, 'prepared' => $prepared, 'method' => $method,
            'payment' => $payment, 'total_cents' => $total, 'region' => $region, 'postcode' => $postcode, 'weight_grams' => $weight, 'input' => $input,
        ];
    }

    /**
     * Places the order: one transaction for the order, the reservation of the goods and the shipment (with its queued waybill).
     * Either everything is stored or nothing.
     *
     * @return array{ok: bool, order_id: ?int, state: array}
     */
    public function place(array $cart, array $input, ?int $userId, string $locale): array
    {
        $state = $this->evaluate($cart, $input, $userId !== null, true);
        $input = $state['input'];   // with the country the shop set, when the buyer is not asked

        if ($state['errors'] !== [] || $state['problems'] !== [] || $state['outcome'] === null || $state['method'] === null || $state['payment'] === null || $state['prepared'] === null) {
            return ['ok' => false, 'order_id' => null, 'state' => $state];
        }

        $currency = $this->currencies->current()->code;
        $outcome = $state['outcome'];

        try {
            $orderId = TransactionManager::transaction(function () use ($state, $input, $userId, $locale, $currency, $outcome): int {
                // the same order of locks for everybody: two buyers of the same goods must not deadlock
                StockLock::variants(array_column($state['lines'], 'variant_id'));

                $items = array_map(fn (array $l): array => [
                    'product_id' => $l['product_id'], 'variant_id' => $l['variant_id'], 'sku' => $l['sku'], 'name' => $l['name'],
                    'options' => $l['options'], 'quantity' => $l['quantity'], 'price_cents' => $l['price_cents'],
                ], $state['lines']);

                $orderId = $this->orders->create([
                    'user_id' => $userId, 'currency' => $currency, 'customer_name' => $input['name'], 'customer_email' => $input['email'], 'customer_phone' => $input['phone'],
                    'country' => $input['country'], 'region' => $state['region'], 'postcode' => $state['postcode'], 'shipping_address' => $input['address'], 'subtotal_cents' => $state['subtotal_cents'], 'delivery_cents' => (int) $state['delivery_cents'],
                    'total_cents' => $state['total_cents'], 'delivery_method_name' => $state['method']['name'], 'payment_method_id' => $state['payment']['id'],
                    'payment_method_name' => $state['payment']['name'], 'lines' => $outcome->lines, 'prices_include_tax' => $this->tax->enabled() && $this->tax->pricesIncludeTax(),
                    'comment' => $input['comment'], 'locale' => $locale,
                    // paid online: the order waits for the payment; otherwise (cash on delivery, transfer) it is simply new
                    'status' => OrderStatus::initial($this->gateways->isOnline((string) ($state['payment']['gateway'] ?? 'offline'))),
                ], $items);

                // Goods are put aside for the order; a StockException (somebody bought the last one a moment ago) rolls everything back.
                foreach ($state['lines'] as $line) {
                    $this->inventory->reserve($line['variant_id'], $line['quantity'], 'order #' . $orderId, $userId, 'order:' . $orderId);
                }

                $this->shipments->attach(
                    $orderId,
                    $state['prepared'],
                    $input['country'],
                    ['name' => $input['name'], 'phone' => $input['phone']],
                    $state['weight_grams'],
                    $state['subtotal_cents'],
                    $currency
                );

                // The order exists, so the buyer's saved cart goes in the same transaction: either both happen or neither.
                if ($userId !== null) {
                    try {
                        $this->carts->clear($userId);
                    } catch (\Throwable $e) {
                        error_log('The saved cart was not cleared: ' . $e->getMessage());   // e.g. the cart tables are not migrated yet: the order itself must not fail
                    }
                }

                // Inside the transaction, and a listener may refuse the order (CheckoutRejected): a plugin that must count something together with the order
                // (the use of a promo code under a row lock) does it here. Other failures of a listener are logged and the order goes on.
                $this->beforeCommit($orderId, $outcome, $userId, $input['email']);

                \App\Orders\OrderEvents::placed($orderId);

                return $orderId;
            });
        } catch (StockException | CheckoutRejected $e) {
            $state['problems'][] = ['key' => $e instanceof CheckoutRejected ? $e->key() : $e->getMessage(), 'params' => $e->params()];

            return ['ok' => false, 'order_id' => null, 'state' => $state];
        }

        return ['ok' => true, 'order_id' => $orderId, 'state' => $state];
    }

    /** Hook "checkout.order_created" (int $orderId, Outcome $outcome, ?int $userId, string $email): only CheckoutRejected stops the order. */
    private function beforeCommit(int $orderId, Outcome $outcome, ?int $userId, string $email): void
    {
        $hooks = \CoreCommerce\Core\Application::getInstance()->make(\CoreCommerce\Core\Hooks\HookService::class);

        if (!$hooks->has('checkout.order_created')) {
            return;
        }

        try {
            $hooks->do('checkout.order_created', $orderId, $outcome, $userId, $email);
        } catch (CheckoutRejected $e) {
            throw $e;
        } catch (\Throwable $e) {
            error_log('Listener of checkout.order_created failed: ' . $e->getMessage());
        }
    }

    /** @return array{id:int,label:string,description:string,carrier:string,fields:array<int,array{key:string,label_key:string,type:string,required:bool,max:int}>,price_cents:int}[] */
    public function deliveryOptions(string $country): array
    {
        $options = [];

        // shown in the visitor's language; the order itself keeps the main-language name (it reads the method anew)
        $methods = $this->delivery->available($country !== '' ? $country : null);
        $methods = $this->catalog?->rows(TranslationSchema::DELIVERY_METHOD, $methods, ['name' => 'name', 'description' => 'description', 'pickup_address' => 'pickup_address']) ?? $methods;

        foreach ($methods as $method) {
            $fields = [];

            foreach ($this->carriers->get($method['carrier'])->destinationFields() as $field) {
                $fields[] = ['key' => $field->key, 'label_key' => $field->labelKey, 'type' => $field->type, 'required' => $field->required, 'max' => $field->maxLength, 'depends_on' => $field->dependsOn, 'label_of' => $field->labelOf];
            }

            // the text field that keeps the readable name of a directory field ("city_name" for "city")
            foreach ($fields as $i => $field) {
                $fields[$i]['name_field'] = null;

                foreach ($fields as $other) {
                    if ($other['label_of'] === $field['key']) {
                        $fields[$i]['name_field'] = $other['key'];
                    }
                }
            }

            $options[] = ['id' => $method['id'], 'name' => $method['name'], 'description' => $method['description'], 'carrier' => $method['carrier'], 'fields' => $fields, 'price_cents' => $method['price_cents'], 'pickup_address' => $method['pickup_address']];
        }

        return $options;
    }

    /** @return array<int,array{id:int,name:string,description:string}> */
    public function paymentOptions(): array
    {
        $methods = $this->payments->available($this->currencies->current()->code);
        $methods = $this->catalog?->rows(TranslationSchema::PAYMENT_METHOD, $methods, ['name' => 'name', 'description' => 'description']) ?? $methods;

        return array_map(fn (array $m): array => ['id' => $m['id'], 'name' => $m['name'], 'description' => $m['description']], $methods);
    }

    /**
     * When checkout does not ask for the country, what the browser sent about it is ignored: the shop's country is used and there is no region.
     *
     * @return array the same input
     */
    public function applyCountryPolicy(array $input): array
    {
        if (!$this->countries->choiceVisible()) {
            $input['country'] = (string) $this->countries->resolve();
            $input['region'] = '';
            $input['postcode'] = '';
        }

        return $input;
    }

    /**
     * Is the typed address required? Not when the method collects the destination itself (a city and a warehouse, an address to the door) or is a pickup point
     * with its own address; only a method that asks the buyer for nothing else needs it.
     */
    public function addressRequired(?array $method): bool
    {
        return $method !== null && (string) ($method['pickup_address'] ?? '') === '' && $this->carriers->get($method['carrier'])->destinationFields() === [];
    }

    /** Does checkout let the buyer choose the country and the region? */
    public function countryChoiceVisible(): bool
    {
        return $this->countries->choiceVisible();
    }

    /** Checkout asks for the state / province only when it changes the tax: the buyer can choose it, the country has regions and a rate exists for one of them (or the tax service wants the region of this country). */
    public function regionRequired(string $country): bool
    {
        return $country !== '' && $this->countries->choiceVisible() && RegionCatalog::hasRegions($country) && $this->tax->enabled() && ($this->rates->hasRegionalRates($country) || $this->tax->providerNeedsRegion($country));
    }

    /** Does checkout ask for the postal code? Only when the tax service of the shop needs it for this country (the USA, Canada with Stripe Tax). */
    public function postcodeRequired(string $country): bool
    {
        return $country !== '' && $this->countries->choiceVisible() && $this->tax->enabled() && $this->tax->providerNeedsPostcode($country);
    }

    /** The postal code the buyer typed, or null when it is not asked; fills $errors. */
    private function checkPostcode(string $country, string $postcode, bool $strict, array &$errors): ?string
    {
        if (!$this->postcodeRequired($country)) {
            return null;
        }

        if ($postcode === '') {
            if ($strict) {
                $errors['postcode'] = 'error_checkout_postcode_required';
            }

            return null;
        }

        $format = match ($country) {
            'US' => '/^\d{5}(-\d{4})?$/',
            'CA' => '/^[A-Z]\d[A-Z] ?\d[A-Z]\d$/',
            default => '/^[A-Z0-9][A-Z0-9 \-]{1,10}$/',
        };

        if (preg_match($format, $postcode) !== 1) {
            $errors['postcode'] = 'error_checkout_postcode_invalid';

            return null;
        }

        return $postcode;
    }

    /** The region ("US-CA") the buyer chose, or null; fills $errors. */
    private function checkRegion(string $country, string $region, bool $strict, array &$errors): ?string
    {
        if ($region === '') {
            if ($strict && $this->regionRequired($country)) {
                $errors['region'] = 'error_checkout_region_required';
            }

            return null;
        }

        if (!RegionCatalog::isQualified($region) || !str_starts_with($region, $country . '-')) {
            $errors['region'] = 'error_checkout_region_other_country';

            return null;
        }

        return $region;
    }

    private function checkContact(array &$input, array &$errors): void
    {
        if ($input['name'] === '') {
            $errors['name'] = 'error_checkout_contact_name_required';
        } elseif (mb_strlen($input['name']) > self::NAME_MAX) {
            $errors['name'] = 'error_checkout_too_long';
        }

        if ($input['email'] === '' || !filter_var($input['email'], FILTER_VALIDATE_EMAIL) || strlen($input['email']) > self::EMAIL_MAX) {
            $errors['email'] = 'error_checkout_email_invalid';
        }

        $phone = PhoneMask::normalize($input['phone'], $this->store->phoneMaskFor($input['country']));

        if ($phone === null) {
            $errors['phone'] = 'error_checkout_phone_invalid';
        } else {
            $input['phone'] = $phone;     // in the shape of the shop's mask
        }

        if (mb_strlen($input['comment']) > self::COMMENT_MAX) {
            $errors['comment'] = 'error_checkout_too_long';
        }
    }

    /** Weight of the goods in grams (a product without a weight counts as 0 = unknown). */
    private function weightGrams(array $lines): int
    {
        $ids = array_values(array_unique(array_filter(array_map(fn (array $l): int => $l['product_id'], $lines))));

        if ($ids === []) {
            return 0;
        }

        $table = Connection::getQuotedTableName('products');
        $stmt = Connection::getInstance()->prepare("SELECT id, weight_kg FROM {$table} WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute($ids);
        $weights = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$id, $kg]) {
            $weights[(int) $id] = $kg !== null ? (int) round((float) $kg * 1000) : 0;
        }

        $grams = 0;

        foreach ($lines as $line) {
            $grams += ($weights[$line['product_id']] ?? 0) * $line['quantity'];
        }

        return $grams;
    }
}
