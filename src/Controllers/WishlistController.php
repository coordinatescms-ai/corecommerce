<?php

namespace App\Controllers;

use App\Models\Product;
use App\Services\StorefrontProductService;
use App\Wishlist\WishlistStore;
use CoreCommerce\Controllers\BaseController;

/** "Улюблені": the page of the list and add / remove (JSON for the heart button, a redirect for a plain form). */
class WishlistController extends BaseController
{
    public function index()
    {
        $store = $this->make(WishlistStore::class);
        $ids = $store->ids();
        $products = $ids === [] ? [] : Product::whereIn('id', $ids)->get();
        $byId = [];

        foreach ($products as $product) {
            $byId[(int) $product->id] = $product;
        }

        // the saved order (newest first); a product deleted meanwhile is simply not there
        $ordered = [];

        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
            }
        }

        $this->view('wishlist', [
            'products' => $ordered,
            'product_cards' => $ordered === [] ? [] : $this->make(StorefrontProductService::class)->cards($ordered),
        ]);
    }

    public function add($id)
    {
        $productId = $this->productId($id);
        $store = $this->make(WishlistStore::class);

        if ($productId === null || !$store->add($productId)) {
            $this->respond(false, $productId === null ? 'wishlist_unavailable' : 'wishlist_full', $store);
        }

        $this->respond(true, 'wishlist_added', $store);
    }

    public function remove($id)
    {
        $productId = $this->productId($id);
        $store = $this->make(WishlistStore::class);

        if ($productId !== null) {
            $store->remove($productId);
        }

        $this->respond(true, 'wishlist_removed', $store);
    }

    /** A real product id or null (the id comes from the URL: digits only, and the product must exist). */
    private function productId(mixed $id): ?int
    {
        $raw = (string) $id;

        if (!ctype_digit($raw) || strlen($raw) > 18 || Product::find((int) $raw) === null) {
            return null;
        }

        return (int) $raw;
    }

    private function respond(bool $ok, string $messageKey, WishlistStore $store): void
    {
        $message = (string) $this->make('translator')->trans($messageKey);

        if ($this->request()->header('X-Requested-With') === 'XMLHttpRequest') {
            $this->json(['ok' => $ok, 'count' => $store->count(), 'message' => $message], $ok ? 200 : 422);
        }

        \CoreCommerce\Core\Http\Flash::add($ok ? 'success' : 'error', $messageKey);
        $this->redirect('/wishlist');
    }
}
