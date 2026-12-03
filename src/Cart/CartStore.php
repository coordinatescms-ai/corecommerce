<?php

namespace App\Cart;

use App\Inventory\InventoryInterface;
use App\Services\CartPriceService;
use CoreCommerce\Core\Security\Auth;
use CoreCommerce\Core\Http\Session;

/**
 * Where the cart lives.
 *  - A guest: in the session only. Nothing is written to the database for a visitor who only looks around
 *    (the session itself can be kept in files or in Redis).
 *  - A logged-in buyer: the session is a fast copy, the database (carts / cart_items) is the saved cart. The first time the session meets a buyer
 *    the guest cart is MERGED into the saved one; later every change is written through, and a change made on another device is noticed
 *    by one cheap query (carts.version) and the session copy is rebuilt.
 *  - An order is placed: the saved cart is deleted in the order's transaction (CheckoutService), the session copy by clear().
 * The browser sends only "add this SKU": prices, names and stock are always read on the server. If the cart tables are missing (a migration is not run yet)
 * the shop keeps working with the session cart alone.
 */
class CartStore
{
    private const CART = 'cart';
    private const MARK = 'cart_sync';

    /** @var \Closure():?int */
    private \Closure $userId;
    private bool $degraded = false;

    public function __construct(
        private CartRepository $repository,
        private CartLineFactory $factory,
        private CartPriceService $prices,
        private InventoryInterface $inventory,
        ?\Closure $userId = null,
    ) {
        $this->userId = $userId ?? static fn (): ?int => Auth::id();
    }

    /** The cart of this visitor: always up to date for a logged-in buyer. */
    public function load(): array
    {
        $this->session();
        $this->sync();
        $cart = $_SESSION[self::CART] ?? [];
        $cart['items'] = is_array($cart['items'] ?? null) ? array_values($cart['items']) : [];

        return $cart + ['subtotal' => 0, 'total' => 0];
    }

    public function save(array $cart): void
    {
        $this->session();
        $_SESSION[self::CART] = $cart;
        $user = ($this->userId)();

        if ($user !== null && !$this->degraded) {
            $this->guard(function () use ($user, $cart): void {
                $this->mark($user, $this->repository->replace($user, $this->quantities($cart)));
            });
        }
    }

    /** The order is placed (or the buyer emptied the cart): the session copy and the saved cart go. */
    public function clear(): void
    {
        $this->session();
        unset($_SESSION[self::CART]);
        $user = ($this->userId)();

        if ($user !== null && !$this->degraded) {
            $this->guard(function () use ($user): void {
                $this->mark($user, $this->repository->clear($user));
            });
        }
    }

    /** Units in the cart, for the header. */
    public function count(): int
    {
        $count = 0;

        foreach ($this->load()['items'] as $item) {
            $count += max(0, (int) ($item['quantity'] ?? 0));
        }

        return $count;
    }

    private function sync(): void
    {
        $user = ($this->userId)();

        if ($user === null || $this->degraded) {
            return;
        }

        $this->guard(function () use ($user): void {
            $mark = $_SESSION[self::MARK] ?? null;

            if (is_array($mark) && ($mark['user'] ?? null) === $user) {
                if ($this->repository->version($user) === (int) $mark['version']) {
                    return;
                }

                // changed on another device: the saved cart is the truth
                $saved = $this->repository->find($user);
                $this->adopt($user, $saved['items']);

                return;
            }

            // The session meets this buyer for the first time: the guest's goods join the saved ones. A cart that belonged to another buyer is not carried over.
            $guest = is_array($mark) ? [] : $this->quantities($_SESSION[self::CART] ?? []);
            $saved = $this->repository->find($user)['items'];

            foreach ($guest as $variantId => $quantity) {
                $sum = ($saved[$variantId] ?? 0) + $quantity;
                $available = $this->inventory->available($variantId);
                $saved[$variantId] = min($sum, CartRepository::MAX_QUANTITY, $available > 0 ? $available : CartRepository::MAX_QUANTITY);
            }

            $this->adopt($user, $saved);
        });
    }

    /** Builds the session cart from SKU => quantity, saves what is still on sale, remembers the version. */
    private function adopt(int $user, array $quantities): void
    {
        $lines = $this->factory->lines($quantities);
        $final = [];

        foreach ($lines as $line) {
            $final[$line['variant_id']] = $line['quantity'];
        }

        $subtotal = 0;

        foreach ($lines as $line) {
            $subtotal += $line['total'];
        }

        $version = $this->repository->replace($user, $final);
        $_SESSION[self::CART] = ['items' => $lines, 'subtotal' => $subtotal, 'total' => $subtotal, 'price_epoch' => $this->prices->epoch()];
        $this->mark($user, $version);
    }

    private function mark(int $user, int $version): void
    {
        $_SESSION[self::MARK] = ['user' => $user, 'version' => $version];
    }

    /** @return array<int,int> variant id => quantity */
    private function quantities(mixed $cart): array
    {
        $out = [];

        foreach (is_array($cart) && is_array($cart['items'] ?? null) ? $cart['items'] : [] as $item) {
            $variantId = (int) ($item['variant_id'] ?? 0);
            $quantity = (int) ($item['quantity'] ?? 0);

            if ($variantId > 0 && $quantity > 0) {
                $out[$variantId] = min(($out[$variantId] ?? 0) + $quantity, CartRepository::MAX_QUANTITY);
            }
        }

        return $out;
    }

    private function guard(callable $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            $this->degraded = true;
            error_log('The saved cart is not available, the session cart is used: ' . $e->getMessage());
        }
    }

    private function session(): void
    {
        Session::start();
    }
}
