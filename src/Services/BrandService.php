<?php

namespace App\Services;

use App\Models\Brand;
use App\Support\Slugger;
use CoreCommerce\Core\Database\Connection;

/**
 * Brands (manufacturers) dictionary. A brand is required for every product; the slug is generated from the name.
 * Errors are translation keys.
 */
class BrandService
{
    public const NAME_MIN = 2;
    public const NAME_MAX = 150;

    /**
     * @return array<int, array{brand: Brand, products: int}> sorted by name
     */
    public function all(): array
    {
        $brands = Brand::all();
        usort($brands, fn ($a, $b) => strnatcasecmp((string) $a->name, (string) $b->name));

        $counts = $this->productCounts();

        return array_map(fn (Brand $b) => ['brand' => $b, 'products' => $counts[(int) $b->id] ?? 0], $brands);
    }

    /**
     * Options of the "brand" select: id => name, sorted by name.
     *
     * @return array<int, array{value: int, label: string}>
     */
    public function options(): array
    {
        return array_map(
            fn (array $row) => ['value' => (int) $row['brand']->id, 'label' => (string) $row['brand']->name],
            $this->all()
        );
    }

    /**
     * @return array{error: ?string, values: array{name: string}}
     */
    public function save(array $input, ?Brand $existing = null): array
    {
        $name = is_string($input['name'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $input['name']) ?? '') : '';
        $values = ['name' => $name];

        if ($name === '' || !mb_check_encoding($name, 'UTF-8')) {
            return ['error' => 'error_brand_name_required', 'values' => $values];
        }

        if (preg_match('/[\p{C}]/u', $name)) {
            return ['error' => 'error_brand_name_invalid', 'values' => $values];
        }

        if (mb_strlen($name) < self::NAME_MIN || mb_strlen($name) > self::NAME_MAX) {
            return ['error' => 'error_brand_name_length', 'values' => $values];
        }

        $ignoreId = $existing !== null ? (int) $existing->id : null;

        if ($this->exists('name', $name, $ignoreId)) {
            return ['error' => 'error_brand_name_taken', 'values' => $values];
        }

        $brand = $existing ?? new Brand();
        $brand->name = $name;

        // The slug is created once (links stay stable when the name is corrected).
        if ($existing === null || (string) $existing->slug === '') {
            $brand->slug = $this->uniqueSlug(Slugger::slug($name, 150), $ignoreId);
        }

        try {
            $brand->save();
        } catch (\RuntimeException $e) {
            $previous = $e->getPrevious();

            if ($previous instanceof \PDOException && (int) ($previous->errorInfo[1] ?? 0) === 1062) {
                return ['error' => 'error_brand_name_taken', 'values' => $values];
            }

            throw $e;
        }

        return ['error' => null, 'values' => $values];
    }

    /** @return ?string translation key of the reason why the brand was not deleted */
    public function delete(Brand $brand): ?string
    {
        if (($this->productCounts()[(int) $brand->id] ?? 0) > 0) {
            return 'error_brand_has_products';
        }

        try {
            $brand->delete();
        } catch (\RuntimeException) {
            // A product got this brand in the meantime: the foreign key refused the deletion.
            return 'error_brand_has_products';
        }

        return null;
    }

    public function existsId(int $id): bool
    {
        return $id > 0 && Brand::find($id) !== null;
    }

    /** @return array<int,int> brand id => number of products */
    private function productCounts(): array
    {
        $table = Connection::getQuotedTableName('products');
        $rows = Connection::getInstance()
            ->query("SELECT brand_id, COUNT(*) FROM {$table} WHERE brand_id IS NOT NULL GROUP BY brand_id")
            ->fetchAll(\PDO::FETCH_NUM);

        $counts = [];

        foreach ($rows as [$id, $count]) {
            $counts[(int) $id] = (int) $count;
        }

        return $counts;
    }

    private function exists(string $column, string $value, ?int $ignoreId): bool
    {
        // The column collation ignores case and accents, so this also finds "ikea" for "IKEA".
        $query = Brand::where($column, '=', $value);

        if ($ignoreId !== null) {
            $query->where('id', '<>', $ignoreId);
        }

        return $query->count() > 0;
    }

    private function uniqueSlug(string $base, ?int $ignoreId): string
    {
        $base = $base !== '' ? $base : 'brand';
        $slug = $base;

        for ($i = 2; $this->exists('slug', $slug, $ignoreId); $i++) {
            $suffix = '-' . $i;
            $slug = substr($base, 0, 150 - strlen($suffix)) . $suffix;
        }

        return $slug;
    }
}
