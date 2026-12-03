<?php

namespace App\Services;

use App\Models\Product;

/**
 * Products with a promotion flag (set on the product card: "Hit", "Sale", "New", "Recommended") for the home carousels:
 * the latest flagged products, at most LIMIT; a product that is out of stock (0) is left out automatically.
 */
class PromoProductService
{
    public const LIMIT = 12;

    /** carousel key => products column */
    public const FLAGS = ['hit' => 'is_hit', 'sale' => 'is_sale', 'new' => 'is_new', 'recommended' => 'is_recommended'];

    /** @return Product[] */
    public function products(string $flag, int $limit = self::LIMIT): array
    {
        $column = self::FLAGS[$flag] ?? null;

        if ($column === null) {
            return [];
        }

        try {
            return Product::where($column, '=', 1)
                ->where('stock', '>', 0)
                ->orderBy('promo_at', 'desc')
                ->orderBy('id', 'desc')
                ->limit(max(1, min($limit, 48)))
                ->get();
        } catch (\PDOException $e) {
            // the migration 2026_11_15_000002_product_promo_lists is not run yet: the home page must still open
            error_log('PromoProductService: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * "Featured products": the products flagged "Recommended" first (the latest flagged first), then the newest products in stock, up to the limit.
     *
     * @return Product[]
     */
    public function featured(int $limit = self::LIMIT): array
    {
        $out = [];
        $newest = Product::where('stock', '>', 0)->orderBy('id', 'desc')->limit($limit)->get();

        foreach (array_merge($this->products('recommended', $limit), $newest) as $product) {
            $out[(int) $product->id] ??= $product;

            if (count($out) >= $limit) {
                break;
            }
        }

        return array_values($out);
    }

    /**
     * "Hits": the products the manager flagged first, then the automatic best sellers (by orders) up to the limit.
     *
     * @param Product[] $automatic
     * @return Product[]
     */
    public function hits(array $automatic, int $limit = self::LIMIT): array
    {
        $out = [];

        foreach (array_merge($this->products('hit', $limit), $automatic) as $product) {
            $out[(int) $product->id] ??= $product;

            if (count($out) >= $limit) {
                break;
            }
        }

        return array_values($out);
    }
}
