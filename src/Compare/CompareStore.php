<?php

namespace App\Compare;

use App\Models\Product;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\Http\Session;

/**
 * The comparison list of a visitor (session only, guest or buyer). Up to LIMIT products, all from one MAIN category
 * (a product of any nested category counts as belonging to its top-level category).
 * add() answers with a status so the page can explain a refusal: ok | exists | limit | category | unknown.
 */
class CompareStore
{
    public const LIMIT = 4;
    private const KEY = 'compare';

    /** @return int[] product ids in the order they were added */
    public function ids(): array
    {
        $this->session();
        $out = [];

        foreach (is_array($_SESSION[self::KEY] ?? null) ? $_SESSION[self::KEY] : [] as $id) {
            if (is_int($id) && $id > 0 && !in_array($id, $out, true) && count($out) < self::LIMIT) {
                $out[] = $id;
            }
        }

        return $out;
    }

    public function has(int $productId): bool
    {
        return in_array($productId, $this->ids(), true);
    }

    public function count(): int
    {
        return count($this->ids());
    }

    /** @param bool $replace start a new list when the product is from another category */
    public function add(int $productId, bool $replace = false): string
    {
        $product = Product::find($productId);

        if ($product === null) {
            return 'unknown';
        }

        $ids = $this->ids();

        if (in_array($productId, $ids, true)) {
            return 'exists';
        }

        if ($ids !== [] && !$replace && $this->categoryOf($ids) !== $this->categoryKey($product)) {
            return 'category';
        }

        if ($replace && $ids !== [] && $this->categoryOf($ids) !== $this->categoryKey($product)) {
            $ids = [];
        }

        if (count($ids) >= self::LIMIT) {
            return 'limit';
        }

        $ids[] = $productId;
        $_SESSION[self::KEY] = $ids;

        return 'ok';
    }

    public function remove(int $productId): void
    {
        $this->session();
        $_SESSION[self::KEY] = array_values(array_filter($this->ids(), static fn (int $id) => $id !== $productId));
    }

    public function clear(): void
    {
        $this->session();
        $_SESSION[self::KEY] = [];
    }

    /** Keeps only the given ids (products deleted meanwhile drop out of the list). */
    public function keepOnly(array $existing): void
    {
        $this->session();
        $_SESSION[self::KEY] = array_values(array_filter($this->ids(), static fn (int $id) => in_array($id, $existing, true)));
    }

    /** The category of the products already in the list (0 = no category). */
    private function categoryOf(array $ids): int
    {
        $first = Product::find($ids[0]);

        return $first === null ? 0 : $this->categoryKey($first);
    }

    /** The top-level category of the product (0 = the product has no category). */
    public function categoryKey(Product $product): int
    {
        return $product->category_id !== null ? $this->rootCategoryId((int) $product->category_id) : 0;
    }

    /** Walks up to the top-level category (a loop in bad data or an absurd depth stops the walk). */
    public function rootCategoryId(int $categoryId): int
    {
        $table = Connection::getQuotedTableName('categories');
        $stmt = Connection::getInstance()->prepare("SELECT parent_id FROM {$table} WHERE id = ?");
        $seen = [];

        while (!isset($seen[$categoryId]) && count($seen) < 20) {
            $seen[$categoryId] = true;
            $stmt->execute([$categoryId]);
            $parent = $stmt->fetchColumn();

            if ($parent === false || $parent === null || (int) $parent < 1) {
                break;
            }

            $categoryId = (int) $parent;
        }

        return $categoryId;
    }

    private function session(): void
    {
        Session::start();
    }
}
