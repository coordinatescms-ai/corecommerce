<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductList;
use App\Models\ProductVariant;

/**
 * Manual product lists of the home page ("Everything for the bathroom"): the manager types SKUs, the list becomes a carousel.
 * A list keeps product ids (in the typed order); a product that is deleted or out of stock is left out of the carousel automatically.
 * Errors are translation keys, per field.
 */
class ProductListService
{
    public const MAX_LISTS = 12;
    public const MAX_ITEMS = 30;
    public const TITLE_MAX = 150;
    public const SKU_MAX = 64;
    public const ORDER_MAX = 9999;

    public function __construct(private LocalizationSettingsService $localization)
    {
    }

    /** @return ProductList[] */
    public function all(): array
    {
        $rows = ProductList::all();
        usort($rows, fn ($a, $b) => [(int) $a->sort_order, (int) $a->id] <=> [(int) $b->sort_order, (int) $b->id]);

        return $rows;
    }

    public function find(int $id): ?ProductList
    {
        return $id > 0 ? ProductList::find($id) : null;
    }

    /** @return array<string,string> locale => title */
    public function titles(ProductList $list): array
    {
        $data = json_decode((string) $list->title, true);

        return is_array($data) ? array_filter(array_map(fn ($v) => is_string($v) ? $v : '', $data), fn ($v) => $v !== '') : [];
    }

    public function title(ProductList $list, string $locale): string
    {
        $titles = $this->titles($list);

        return $titles[$locale] ?? (string) (reset($titles) ?: '');
    }

    /** @return int[] */
    public function productIds(ProductList $list): array
    {
        $ids = json_decode((string) $list->product_ids, true);

        return is_array($ids) ? array_values(array_unique(array_filter(array_map('intval', $ids), fn ($i) => $i > 0))) : [];
    }

    public function blankValues(): array
    {
        $order = 10;

        foreach ($this->all() as $list) {
            $order = max($order, (int) $list->sort_order + 10);
        }

        return ['enabled' => true, 'sort' => (string) min($order, self::ORDER_MAX), 'titles' => [], 'skus' => ''];
    }

    public function valuesOf(ProductList $list): array
    {
        return [
            'enabled' => (int) $list->is_enabled === 1,
            'sort' => (string) (int) $list->sort_order,
            'titles' => $this->titles($list),
            'skus' => implode("\n", $this->skusOf($this->productIds($list))),
        ];
    }

    /**
     * Products of the lists for the home page: only enabled lists, only products that exist and are in stock.
     *
     * @return array<int,array{title: string, products: Product[]}>
     */
    public function active(string $locale): array
    {
        $out = [];

        try {
            $lists = $this->all();
        } catch (\PDOException $e) {
            // the migration 2026_11_15_000002_product_promo_lists is not run yet: the home page must still open
            error_log('ProductListService: ' . $e->getMessage());

            return [];
        }

        foreach ($lists as $list) {
            if ((int) $list->is_enabled !== 1) {
                continue;
            }

            $products = $this->availableProducts($this->productIds($list));

            if ($products !== []) {
                $out[] = ['title' => $this->title($list, $locale), 'products' => $products];
            }
        }

        return $out;
    }

    /**
     * @param int[] $ids
     * @return Product[] in the order of $ids, in stock only
     */
    public function availableProducts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $byId = [];

        foreach (Product::whereIn('id', $ids)->get() as $product) {
            $byId[(int) $product->id] = $product;
        }

        $out = [];

        foreach ($ids as $id) {
            if (isset($byId[$id]) && (int) $byId[$id]->stock > 0) {
                $out[] = $byId[$id];
            }
        }

        return $out;
    }

    /**
     * Admin search by SKU / product name: for the "add" suggestions.
     *
     * @return array<int,array{sku: string, name: string, stock: int}>
     */
    public function search(string $query): array
    {
        $query = trim($query);

        if ($query === '' || mb_strlen($query) > 80 || !mb_check_encoding($query, 'UTF-8')) {
            return [];
        }

        $out = [];
        $needle = mb_strtolower($query);

        foreach (ProductVariant::where('sku', 'like', '%' . addcslashes($query, '%_\\') . '%')->orderBy('sku')->limit(10)->get() as $variant) {
            $out[(string) $variant->sku] = (int) $variant->product_id;
        }

        $products = [];

        foreach (Product::where('name', 'like', '%' . addcslashes($query, '%_\\') . '%')->orderBy('name')->limit(10)->get() as $product) {
            $products[(int) $product->id] = $product;
        }

        $byId = $products;
        $missing = array_diff(array_unique(array_values($out)), array_keys($byId));

        if ($missing !== []) {
            foreach (Product::whereIn('id', array_values($missing))->get() as $product) {
                $byId[(int) $product->id] = $product;
            }
        }

        $rows = [];

        foreach ($out as $sku => $productId) {
            if (isset($byId[$productId])) {
                $rows[$sku] = ['sku' => $sku, 'name' => (string) $byId[$productId]->name, 'stock' => (int) $byId[$productId]->stock];
            }
        }

        foreach ($this->skusOf(array_keys($products)) as $productId => $sku) {
            $rows[$sku] ??= ['sku' => $sku, 'name' => (string) $products[$productId]->name, 'stock' => (int) $products[$productId]->stock];
        }

        unset($needle);

        return array_slice(array_values($rows), 0, 12);
    }

    /**
     * @return array{saved: bool, errors: array<string,string>, params: array<string,array>, warnings: string[], values: array}
     */
    public function save(array $input, ?ProductList $existing = null): array
    {
        $errors = [];
        $params = [];
        $warnings = [];
        $locales = $this->localization->formValues()['locales'];
        $values = [
            'enabled' => ($input['enabled'] ?? '') === '1',
            'sort' => $this->text($input['sort'] ?? ''),
            'titles' => [],
            'skus' => is_string($input['skus'] ?? null) && mb_check_encoding($input['skus'], 'UTF-8') ? str_replace(["\r\n", "\r"], "\n", $input['skus']) : '',
        ];

        if ($existing === null && count($this->all()) >= self::MAX_LISTS) {
            $errors['form'] = 'error_list_limit';
            $params['form'] = ['max' => self::MAX_LISTS];
        }

        $any = false;

        foreach ($locales as $code) {
            $title = $this->text(is_array($input['title'] ?? null) ? ($input['title'][$code] ?? '') : '');
            $values['titles'][$code] = $title;
            $any = $any || $title !== '';

            if (preg_match('/[\p{C}]/u', $title)) {
                $errors['title.' . $code] = 'error_list_title_invalid';
            } elseif (mb_strlen($title) > self::TITLE_MAX) {
                $errors['title.' . $code] = 'error_list_title_long';
                $params['title.' . $code] = ['max' => self::TITLE_MAX];
            }
        }

        if (!$any) {
            $errors['title'] = 'error_list_title_required';
        }

        if ($values['sort'] === '') {
            $values['sort'] = $existing === null ? $this->blankValues()['sort'] : (string) (int) $existing->sort_order;
        }

        if (!preg_match('/^\d{1,4}$/', $values['sort'])) {
            $errors['sort'] = 'error_banner_order_invalid';
            $params['sort'] = ['max' => self::ORDER_MAX];
        }

        $parsed = $this->parseSkus($values['skus']);

        if ($parsed['duplicates'] > 0) {
            $warnings[] = 'warning_list_duplicates';
        }

        if ($parsed['skus'] === []) {
            $errors['skus'] = 'error_list_skus_required';
        } elseif (count($parsed['skus']) > self::MAX_ITEMS) {
            $errors['skus'] = 'error_list_too_many';
            $params['skus'] = ['max' => self::MAX_ITEMS];
        } elseif ($parsed['long'] !== []) {
            $errors['skus'] = 'error_list_sku_long';
            $params['skus'] = ['max' => self::SKU_MAX];
        }

        $ids = [];

        if (!isset($errors['skus'])) {
            $resolved = $this->resolve($parsed['skus']);

            if ($resolved['unknown'] !== []) {
                $errors['skus'] = 'error_list_unknown_skus';
                $params['skus'] = ['skus' => implode(', ', array_slice($resolved['unknown'], 0, 10)) . (count($resolved['unknown']) > 10 ? '…' : '')];
            } else {
                $ids = $resolved['ids'];

                if (count($ids) < count($parsed['skus'])) {
                    $warnings[] = 'warning_list_same_product';
                }
            }
        }

        if ($errors !== []) {
            return ['saved' => false, 'errors' => $errors, 'params' => $params, 'warnings' => [], 'values' => $values];
        }

        $list = $existing ?? new ProductList();
        $titles = array_filter($values['titles'], fn ($t) => $t !== '');
        $list->title = json_encode($titles, JSON_UNESCAPED_UNICODE);
        $list->product_ids = json_encode($ids);
        $list->is_enabled = $values['enabled'] ? 1 : 0;
        $list->sort_order = (int) $values['sort'];
        $list->save();

        if (array_filter($this->availableProducts($ids), fn () => true) === []) {
            $warnings[] = 'warning_list_none_in_stock';
        }

        return ['saved' => true, 'errors' => [], 'params' => [], 'warnings' => array_values(array_unique($warnings)), 'values' => $values];
    }

    public function toggle(ProductList $list): void
    {
        $list->is_enabled = (int) $list->is_enabled === 1 ? 0 : 1;
        $list->save();
    }

    public function delete(ProductList $list): void
    {
        $list->delete();
    }

    public function reorder(mixed $order): bool
    {
        if (!is_array($order) || $order === []) {
            return false;
        }

        foreach ($order as $value) {
            if (!is_string($value) || !preg_match('/^\d{1,4}$/', $value)) {
                return false;
            }
        }

        foreach ($this->all() as $list) {
            $id = (string) (int) $list->id;

            if (isset($order[$id]) && (int) $order[$id] !== (int) $list->sort_order) {
                $list->sort_order = (int) $order[$id];
                $list->save();
            }
        }

        return true;
    }

    /**
     * @return array{skus: string[], duplicates: int, long: string[]} typed SKUs: split by new line, comma, semicolon or space; duplicates removed
     */
    public function parseSkus(string $raw): array
    {
        $seen = [];
        $skus = [];
        $long = [];
        $duplicates = 0;

        foreach (preg_split('/[\s,;]+/u', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $sku) {
            $key = mb_strtolower($sku);

            if (isset($seen[$key])) {
                $duplicates++;

                continue;
            }

            $seen[$key] = true;
            $skus[] = $sku;

            if (mb_strlen($sku) > self::SKU_MAX) {
                $long[] = $sku;
            }
        }

        return ['skus' => $skus, 'duplicates' => $duplicates, 'long' => $long];
    }

    /**
     * @param string[] $skus
     * @return array{ids: int[], unknown: string[]} product ids in the typed order (a product once)
     */
    private function resolve(array $skus): array
    {
        $map = [];

        foreach (ProductVariant::whereIn('sku', $skus)->get() as $variant) {
            $map[mb_strtolower((string) $variant->sku)] = (int) $variant->product_id;
        }

        $ids = [];
        $unknown = [];

        foreach ($skus as $sku) {
            $productId = $map[mb_strtolower($sku)] ?? null;

            if ($productId === null) {
                $unknown[] = $sku;
            } elseif (!in_array($productId, $ids, true)) {
                $ids[] = $productId;
            }
        }

        return ['ids' => $ids, 'unknown' => $unknown];
    }

    /**
     * The first (lowest sort order) SKU of every product.
     *
     * @param int[] $ids
     * @return array<int,string> product id => sku, in the order of $ids
     */
    private function skusOf(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $first = [];
        $variants = ProductVariant::whereIn('product_id', $ids)->orderBy('sort_order')->orderBy('id')->get();

        foreach ($variants as $variant) {
            $first[(int) $variant->product_id] ??= (string) $variant->sku;
        }

        $out = [];

        foreach ($ids as $id) {
            if (isset($first[$id])) {
                $out[$id] = $first[$id];
            }
        }

        return $out;
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? trim(preg_replace('/\s+/u', ' ', $value) ?? '') : '';
    }
}
