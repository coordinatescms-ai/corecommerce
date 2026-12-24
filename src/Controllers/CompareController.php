<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Compare\CompareService;
use App\Compare\CompareStore;
use App\Models\Product;
use App\Services\CategoryCatalog;
use CoreCommerce\Controllers\BaseController;

/** "Порівняння": the table page and add / remove / clear (JSON for the buttons, a redirect for plain forms). */
class CompareController extends BaseController
{
    public function index()
    {
        $store = $this->make(CompareStore::class);
        $ids = $store->ids();
        $found = $ids === [] ? [] : Product::whereIn('id', $ids)->get();
        $byId = [];

        foreach ($found as $product) {
            $byId[(int) $product->id] = $product;
        }

        $products = [];

        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $products[] = $byId[$id];
            }
        }

        $store->keepOnly(array_map(fn (Product $p) => (int) $p->id, $products));
        $category = null;

        if ($products !== []) {
            $root = $store->categoryKey($products[0]);      // the main category the whole list belongs to
            // from the catalog: the name is in the visitor's language
            $category = $root > 0 ? $this->make(CategoryCatalog::class)->find($root) : null;
        }

        $notice = $_SESSION['compare_notice'] ?? null;
        unset($_SESSION['compare_notice']);

        $this->view('compare', [
            'notice' => is_string($notice) ? $notice : null,
            'table' => $products === [] ? ['cards' => [], 'rows' => [], 'has_diff' => false] : $this->make(CompareService::class)->table($products),
            'category' => $category,
            'category_url' => $category ? $this->make(CategoryCatalog::class)->url($category) : null,
            'limit' => CompareStore::LIMIT,
        ]);
    }

    public function add($id)
    {
        $store = $this->make(CompareStore::class);
        $raw = (string) $id;
        $status = ctype_digit($raw) && strlen($raw) <= 18
            ? $store->add((int) $raw, $this->request()->post->string('replace') === '1')
            : 'unknown';

        $map = [
            'ok' => 'compare_added', 'exists' => 'compare_added', 'limit' => 'compare_full',
            'category' => 'compare_other_category', 'unknown' => 'compare_unavailable',
        ];
        $this->respond(in_array($status, ['ok', 'exists'], true), $map[$status], $store, $status);
    }

    public function remove($id)
    {
        $store = $this->make(CompareStore::class);

        if (ctype_digit((string) $id) && strlen((string) $id) <= 18) {
            $store->remove((int) $id);
        }

        $this->respond(true, 'compare_removed', $store, 'ok');
    }

    public function clear()
    {
        $store = $this->make(CompareStore::class);
        $store->clear();
        $this->respond(true, 'compare_cleared', $store, 'ok');
    }

    private function respond(bool $ok, string $messageKey, CompareStore $store, string $status): void
    {
        $message = (string) $this->make('translator')->trans($messageKey, ['max' => CompareStore::LIMIT]);

        if ($this->request()->header('X-Requested-With') === 'XMLHttpRequest') {
            $this->json(['ok' => $ok, 'code' => $status, 'count' => $store->count(), 'message' => $message], $ok ? 200 : ($status === 'category' ? 409 : 422));
        }

        if (!$ok) {
            $_SESSION['compare_notice'] = $message;   // shown on the page (the text has a parameter, so not through Flash)
        }

        $this->redirect('/compare');
    }
}
