<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Cart\CartTranslator;
use App\Services\CheckoutService;
use App\Services\CountryOptionsService;
use App\Services\CurrencyService;
use App\Services\CheckoutCountryService;
use App\Support\CurrencyFormat;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Security\Auth;
use CoreCommerce\Core\Http\Session;

/** The checkout page: contacts, address, delivery, payment, a live summary, and placing the order. */
class CheckoutController extends BaseController
{
    private const TOKEN = 'checkout_token';
    private const DONE = 'order_done';

    public function index()
    {
        $cart = $this->cart();

        if ($cart['items'] === []) {
            $this->redirect('/cart');

            return;
        }

        $this->page($cart, $this->defaults(), true);
    }

    /** Live summary for the page script: same calculation as placing the order, but nothing is required yet. */
    public function summary()
    {
        $service = $this->make(CheckoutService::class);
        $state = $service->evaluate($this->cart(), $service->input($this->request()->post->all()), Auth::check(), false);

        $this->json(['ok' => true] + $this->summaryData($state));
    }

    public function place()
    {
        $cart = $this->cart();
        $token = $_SESSION[self::TOKEN] ?? null;
        $sent = $this->request()->post->get('checkout_token');

        // A single-use token: a double click or a reload of the POST cannot place the order twice.
        if ($cart['items'] === [] || !is_string($token) || !is_string($sent) || !hash_equals($token, $sent)) {
            $this->redirect($cart['items'] === [] ? '/cart' : '/checkout');

            return;
        }

        $service = $this->make(CheckoutService::class);
        $input = $service->input($this->request()->post->all());
        $result = $service->place($cart, $input, Auth::id(), $this->make('locale')->getLocale());

        if (!$result['ok']) {
            http_response_code(422);
            $this->page($cart, $input, false, $result['state']);

            return;
        }

        $this->make(\App\Cart\CartStore::class)->clear();
        unset($_SESSION[self::TOKEN]);
        $_SESSION[self::DONE] = ['id' => $result['order_id'], 'name' => $input['name']];

        // Paid online: the buyer goes to the payment page (the order waits in "awaiting payment"); otherwise the order is simply accepted.
        if ($this->make(\App\Payment\GatewayRegistry::class)->isOnline((string) ($result['state']['payment']['gateway'] ?? ''))) {
            $_SESSION[PaymentController::SESSION_ORDER] = $result['order_id'];
            $this->redirect('/checkout/pay');

            return;
        }

        $this->redirect('/checkout/success');
    }

    /** Shown once after a placed order; a reload (or opening it directly) leads away, so the page does not "remember" the order. */
    public function success()
    {
        $this->startSession();
        $done = $_SESSION[self::DONE] ?? null;
        unset($_SESSION[self::DONE]);

        if (!is_array($done)) {
            $this->redirect('/');

            return;
        }

        // The wording lives in the language files (checkout_success_message), so every language of the shop has its own.
        $this->view('checkout_success', [
            'order_number' => $done['id'],
            'message' => $this->text('checkout_success_message', ['order' => (string) $done['id'], 'name' => (string) $done['name']]),
        ]);
    }

    /** @param array|null $state result of CheckoutService::evaluate() when the page is shown again after a refused order */
    private function page(array $cart, array $values, bool $fresh, ?array $state = null): void
    {
        $service = $this->make(CheckoutService::class);
        $locale = $this->make('locale')->getLocale();
        $countries = $this->make(CountryOptionsService::class);

        if ($fresh || !isset($_SESSION[self::TOKEN])) {
            $_SESSION[self::TOKEN] = bin2hex(random_bytes(16));
        }

        $state ??= $service->evaluate($cart, $values, Auth::check(), false);
        $country = $state['input']['country'];

        $this->view('checkout', [
            'values' => $values,
            'errors' => $state['errors'],
            'problems' => $this->problemTexts($state),
            'token' => $_SESSION[self::TOKEN],
            'show_country' => $service->countryChoiceVisible(),
            'country_options' => $service->countryChoiceVisible() ? $countries->options($locale, [$country]) : [],
            'region_list' => $countries->regionOptions($country, $locale),
            'region_required' => $service->regionRequired($country),
            'postcode_required' => $service->postcodeRequired($country),
            'delivery_options' => $service->deliveryOptions($country),
            'payment_options' => $service->paymentOptions(),
            'summary' => $this->summaryData($state),
            'cart_items' => $this->make(CartTranslator::class)->checkoutLines($state['lines']),
            'limits' => ['name' => CheckoutService::NAME_MAX, 'email' => CheckoutService::EMAIL_MAX, 'comment' => CheckoutService::COMMENT_MAX, 'address' => CheckoutService::ADDRESS_MAX],
            'address_required' => $service->addressRequired($state['method']),
            'phone_country' => $country,
        ]);
    }

    /** What the summary block shows, already formatted: the page renders it, the script replaces it on every change. */
    private function summaryData(array $state): array
    {
        $money = fn (int $cents): string => $this->currency()->format($cents / 100);
        $rows = [['label' => $this->text('subtotal'), 'text' => $money($state['subtotal_cents']), 'type' => 'subtotal', 'included' => false]];

        foreach ($state['outcome']?->lines ?? [] as $line) {
            $rows[] = ['label' => $line['label'], 'text' => $money($line['cents']), 'type' => $line['type'], 'included' => $line['included']];
        }

        $delivery = null;

        if ($state['method'] !== null) {
            $free = $state['outcome'] !== null && $state['outcome']->freeDelivery;
            // "Include the delivery cost in the total" is off: the buyer sees the carrier's rate, but it is not part of what he pays.
            $tariff = (int) ($state['delivery_tariff_cents'] ?? 0);
            $notCharged = !$free && $state['delivery_cents'] === 0 && $tariff > 0;
            $delivery = [
                'known' => $state['delivery_cents'] !== null,
                'text' => $state['delivery_cents'] === null ? null : ($free ? $this->text('checkout_delivery_free') : $money($notCharged ? $tariff : $state['delivery_cents'])),
                'free' => $free,
                'note' => $notCharged ? $this->text('checkout_delivery_not_charged') : '',
            ];
        }

        $input = $state['input'];
        $errors = [];

        foreach ($state['errors'] as $field => $key) {
            $errors[$field] = $this->text($key);
        }

        return [
            'rows' => $rows,
            'delivery' => $delivery,
            'total' => $money($state['total_cents']),
            'problems' => $this->problemTexts($state),
            'errors' => $errors,
            'hidden_delivery' => $state['outcome']?->hiddenDelivery ?? [],
            'hidden_payment' => $state['outcome']?->hiddenPayment ?? [],
            'delivery_ids' => array_column($this->make(CheckoutService::class)->deliveryOptions($input['country']), 'id'),
            'region_required' => $this->make(CheckoutService::class)->regionRequired($input['country']),
            'postcode_required' => $this->make(CheckoutService::class)->postcodeRequired($input['country']),
            'address_required' => $this->make(CheckoutService::class)->addressRequired($state['method']),
        ];
    }

    /** @return string[] the problems of the order as sentences, product names in the visitor's language */
    private function problemTexts(array $state): array
    {
        $problems = $this->make(CartTranslator::class)->problems($state['problems'], $state['lines']);

        return array_map(fn (array $p): string => $this->text($p['key'], $p['params']), $problems);
    }

    private function defaults(): array
    {
        $user = Auth::user();
        // The country the shop sets (default country, else the visitor's by IP, else the only allowed one); with the choice on it is just the preselected one.
        $country = (string) $this->make(CheckoutCountryService::class)->resolve();

        return [
            'name' => (string) ($user['name'] ?? ''), 'email' => (string) ($user['email'] ?? ''), 'phone' => '', 'country' => $country, 'region' => '', 'postcode' => '', 'address' => '',
            'delivery' => 0, 'payment' => 0, 'destination' => [], 'comment' => '',
        ];
    }

    private function cart(): array
    {
        $this->startSession();

        return $this->make(\App\Cart\CartStore::class)->load();
    }

    private function startSession(): void
    {
        Session::start();
    }

    private function currency(): CurrencyFormat
    {
        return $this->make(CurrencyService::class)->current();
    }

    /** @param array<string, scalar> $params */
    private function text(string $key, array $params = []): string
    {
        return (string) $this->make('translator')->trans($key, $params);
    }
}
