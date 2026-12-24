<?php

declare(strict_types=1);

namespace App\Controllers;

use CoreCommerce\Controllers\BaseController;
use App\Cart\CartStore;
use App\Cart\CartTranslator;
use App\Inventory\InventoryInterface;
use App\Models\Product;
use App\Services\CartPriceService;
use App\Services\CheckoutService;
use App\Services\CheckoutPricingService;
use App\Services\CurrencyService;
use App\Tax\TaxItem;
use CoreCommerce\Core\Security\Auth;
use App\Services\StorefrontProductService;
use App\Support\Money;

class CartController extends BaseController
{
    public function index()
    {
        $cart = $this->priced($this->getCart());
        // shown in the visitor's language; this copy is never saved (the cart keeps the shop's main language)
        $cart['items'] = $this->make(CartTranslator::class)->cartItems($cart['items']);

        $this->view('cart', [
            'cart' => $cart,
        ]);
    }

    /**
     * Adds a SKU (variant) of a product. A product with options needs variant_id (the page sends the chosen one);
     * a product without options is added by its single default SKU. The price and the quantity come from the SKU.
     */
    public function add($productId)
    {
        $product = ctype_digit((string) $productId) ? Product::find((int) $productId) : null;

        if (!$product) {
            $this->fail('cart_unavailable');
            return;
        }

        $storefront = $this->make(StorefrontProductService::class);
        $raw = $this->request()->post->get('variant_id');
        $variantId = is_string($raw) && ctype_digit($raw) && strlen($raw) <= 18 ? (int) $raw : null;

        if ($variantId === null) {
            if ((int) $product->has_options === 1) {
                $this->fail('cart_choose_options', '/products/' . rawurlencode((string) $product->slug));
                return;
            }

            $variantId = $storefront->defaultVariantId((int) $product->id);
        }

        $variant = $variantId !== null ? $storefront->variantForCart((int) $product->id, $variantId) : null;
        $stock = $variant !== null ? $this->make(InventoryInterface::class)->available($variant['id']) : 0;

        if ($variant === null || $stock < 1) {
            $this->fail('cart_unavailable');
            return;
        }

        $quantity = max(1, min(9999, $this->request()->post->toInt('quantity', 1)));
        $cart = $this->getCart();
        $limited = false;

        $found = false;
        foreach ($cart['items'] as $index => $item) {
            if (($item['variant_id'] ?? null) === $variant['id']) {
                $newQuantity = min($item['quantity'] + $quantity, $stock);
                $limited = $item['quantity'] + $quantity > $stock;
                $cart['items'][$index]['quantity'] = $newQuantity;
                $cart['items'][$index]['product']['price'] = $variant['price'];
                $cart['items'][$index]['product']['stock'] = $stock;
                $cart['items'][$index]['total'] = $this->lineTotal($variant['price'], $newQuantity);
                $found = true;
                break;
            }
        }

        if (!$found) {
            $newQuantity = min($quantity, $stock);
            $limited = $quantity > $stock;
            $photo = $this->make(StorefrontProductService::class)->page($product)['images'][0]['thumb'] ?? null;
            $cart['items'][] = [
                'product' => ['id' => (int) $product->id, 'name' => (string) $product->name, 'slug' => (string) $product->slug,
                    'description' => (string) ($product->description ?? ''), 'price' => $variant['price'], 'stock' => $stock],
                'variant_id' => $variant['id'],
                'sku' => $variant['sku'],
                'options' => $variant['labels'],
                'image' => $photo,
                'quantity' => $newQuantity,
                'total' => $this->lineTotal($variant['price'], $newQuantity),
            ];
        }

        $this->calculateTotals($cart);
        $this->saveCart($cart);

        if ($this->wantsJson()) {
            $count = 0;
            foreach ($cart['items'] as $line) {
                $count += (int) $line['quantity'];
            }

            $this->json([
                'ok' => true,
                'count' => $count,
                'message' => $this->text($limited ? 'cart_added_limited' : 'cart_added', ['count' => $newQuantity]),
                'limited' => $limited,
            ]);
        }

        $this->redirect('/cart');
    }

    public function update($itemId)
    {
        $quantity = $this->request()->post->toInt('quantity', 1);

        if ($quantity < 1) {
            $this->remove($itemId);
            return;
        }

        $cart = $this->getCart();

        if (isset($cart['items'][$itemId])) {
            $item = $cart['items'][$itemId];
            $stock = isset($item['variant_id'])
                ? $this->make(InventoryInterface::class)->available((int) $item['variant_id'])
                : (int) ($item['product']['stock'] ?? 0);

            if ($stock > 0) {
                $quantity = min($quantity, $stock);
            }

            $cart['items'][$itemId]['quantity'] = $quantity;
            $cart['items'][$itemId]['total'] = $this->lineTotal((string) $cart['items'][$itemId]['product']['price'], $quantity);
        }

        $this->calculateTotals($cart);
        $this->saveCart($cart);

        $this->redirect('/cart');
    }

    public function remove($itemId)
    {
        $cart = $this->getCart();

        if (isset($cart['items'][$itemId])) {
            unset($cart['items'][$itemId]);
            $cart['items'] = array_values($cart['items']);
        }

        $this->calculateTotals($cart);
        $this->saveCart($cart);

        $this->redirect('/cart');
    }

    /** The page script sends X-Requested-With: it gets JSON and stays on the page; a plain form post gets a redirect. */
    private function wantsJson(): bool
    {
        return $this->request()->header('X-Requested-With') === 'XMLHttpRequest';
    }

    /** A refused "add to cart": JSON for the page script, otherwise back to the page (or to $redirect). */
    private function fail(string $messageKey, ?string $redirect = null): void
    {
        if ($this->wantsJson()) {
            $this->json(['ok' => false, 'message' => $this->text($messageKey), 'redirect' => $redirect], 422);
        }

        if ($redirect !== null) {
            $this->redirect($redirect);
        }

        $this->back();
    }

    /** @param array<string, scalar> $params */
    private function text(string $key, array $params = []): string
    {
        return (string) $this->make('translator')->trans($key, $params);
    }

    /** price (DECIMAL string) x quantity, exact (integer cents), as a number. */
    private function lineTotal(string $price, int $quantity): float
    {
        return Money::cents($price) * $quantity / 100;
    }

    private function getCart(): array
    {
        return $this->withCurrentPrices($this->make(CartStore::class)->load());
    }

    /**
     * After the shop currency is switched the prices a cart remembers are out of date: they are read again
     * (a SKU that is no longer sold is dropped). The cart carries the marker of the prices it was last checked against.
     */
    private function withCurrentPrices(array $cart): array
    {
        $prices = $this->make(CartPriceService::class);
        $epoch = $prices->epoch();

        if (($cart['price_epoch'] ?? CartPriceService::NONE) === $epoch) {
            return $cart;
        }

        $current = $prices->prices(array_map(fn (array $item): int => (int) ($item['variant_id'] ?? 0), $cart['items']));
        $items = [];

        foreach ($cart['items'] as $item) {
            $price = $current[(int) ($item['variant_id'] ?? 0)] ?? null;

            if ($price === null) {
                continue;
            }

            $item['product']['price'] = $price;
            $item['total'] = $this->lineTotal($price, (int) $item['quantity']);
            $items[] = $item;
        }

        $cart['items'] = $items;
        $cart['price_epoch'] = $epoch;
        $this->calculateTotals($cart);
        $this->saveCart($cart);

        return $cart;
    }

    private function saveCart(array $cart): void
    {
        $this->make(CartStore::class)->save($cart);
    }

    private function calculateTotals(array &$cart): void
    {
        $subtotal = 0;

        foreach ($cart['items'] as $item) {
            $subtotal += $item['total'];
        }

        // Everything on top of the goods (discounts, fees, tax, delivery) comes from the rules of checkout: see priced().
        $cart['subtotal'] = $subtotal;
        $cart['total'] = $subtotal;
    }

    /**
     * The cart as the buyer sees it: the goods plus what the rules of checkout add or take off.
     * Not saved in the session — the rules may change while the cart waits. Delivery is chosen at checkout, so it is not here.
     */
    private function priced(array $cart): array
    {
        $cart['lines'] = [];
        $cart['errors'] = [];
        $cart['can_order'] = $cart['items'] !== [];

        if ($cart['items'] === []) {
            $cart['total'] = 0;

            return $cart;
        }

        // What the shop can really sell now: a SKU that is gone or has less stock than the cart asks for blocks the order until the buyer fixes the line.
        $blocked = false;

        // names in the problem messages are in the visitor's language
        $translator = $this->make(CartTranslator::class);

        foreach ($translator->checkoutLines($this->make(CheckoutService::class)->lines($cart)) as $index => $line) {
            $cart['items'][$index]['available'] = $line['available'];

            if ($line['problem'] !== null) {
                $cart['items'][$index]['problem'] = $this->text($line['problem'], ['name' => $line['name'], 'available' => $line['available']]);
                $blocked = true;
            }
        }

        $quantity = 0;
        $taxItems = [];

        foreach ($cart['items'] as $item) {
            $quantity += (int) $item['quantity'];
            $taxItems[] = new TaxItem((int) ($item['product']['id'] ?? 0), Money::cents(number_format((float) $item['total'], 2, '.', '')), (int) $item['quantity']);
        }

        $outcome = $this->make(CheckoutPricingService::class)->evaluate(Money::cents(number_format((float) $cart['subtotal'], 2, '.', '')), $quantity, Auth::check(), null, null, null, null, $taxItems, ['channel' => 'storefront', 'variants' => array_map(static fn (array $i): int => (int) ($i['variant_id'] ?? 0), $cart['items'])]);
        $format = $this->make(CurrencyService::class)->current();

        foreach ($outcome->lines as $line) {
            $cart['lines'][] = ['label' => $line['label'], 'type' => $line['type'], 'included' => $line['included'], 'amount' => $line['cents'] / 100];
        }

        foreach ($outcome->errors as $error) {
            $cart['errors'][] = $this->text($error['key'], ['amount' => $format->format($error['params']['amount'] / 100)]);
        }

        $cart['total'] = $outcome->totalCents() / 100;
        $cart['can_order'] = $outcome->canOrder() && !$blocked;

        return $cart;
    }
}
