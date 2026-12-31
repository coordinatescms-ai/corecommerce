<?php

declare(strict_types=1);

namespace App\Services;

use App\Profit\CostService;
use App\Models\Category;
use App\Catalog\ProductCategories;
use App\Models\Product;
use App\Support\MeasureUnits;
use App\Support\Money;
use App\Support\Slugger;
use App\Translation\TranslationForm;
use App\Translation\TranslationSchema;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\TransactionManager;

/**
 * Business logic of the product admin: list, validation, saving (product + default variant + static attributes +
 * filter index in ONE transaction) and deletion. Errors are translation keys indexed by field.
 *
 * A product without options has ONE default variant (options_hash = sha1('')): the price, old price, stock and SKU
 * entered in the form belong to it, and products.price / old_price / stock are the cached copy.
 */
class ProductService
{
    public const NAME_MIN = 2;
    public const NAME_MAX = 255;
    public const SLUG_MAX = 255;
    public const DESCRIPTION_MAX = 20000;
    public const META_TITLE_MAX = 255;
    public const META_DESCRIPTION_MAX = 500;
    public const CUSTOMS_DESCRIPTION_MAX = 255;
    public const SKU_MAX = 64;
    public const PER_PAGE = 20;
    /** Page sizes the admin list offers. */
    public const PER_PAGE_CHOICES = [20, 50, 100, 200];

    public function __construct(
        private BrandService $brands,
        private ProductAttributeService $attributes,
        private ProductOptionService $options,
        private VariantService $variants,
        private FacetIndexer $facets,
        private ?MeasureUnits $units = null,
        private ?CurrencyService $currencies = null,
        private ?TaxClassService $taxClasses = null,
        private ?TranslationForm $translations = null
    ) {
    }

    /**
     * Every product of the list with these filters, not only one page (the export).
     *
     * @return list<int>
     */
    public function ids(string $search, ?array $categoryIds = null): array
    {
        [$where, $params] = $this->filter($search, $categoryIds);
        $products = Connection::getQuotedTableName('products');
        $stmt = Connection::getInstance()->prepare("SELECT p.id FROM {$products} p {$where} ORDER BY p.id");
        $stmt->execute($params);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** @return array{0: string, 1: list<mixed>} the WHERE of the product list (alias p) and its values */
    private function filter(string $search, ?array $categoryIds): array
    {
        $variants = Connection::getQuotedTableName('product_variants');
        $search = trim($search);
        $conditions = [];
        $params = [];

        if ($search !== '') {
            $like = '%' . addcslashes($search, '\\%_') . '%';
            $conditions[] = "(p.name LIKE ? OR EXISTS (SELECT 1 FROM {$variants} v WHERE v.product_id = p.id AND v.sku LIKE ?))";
            $params = [$like, $like];
        }

        if ($categoryIds === []) {
            $conditions[] = 'p.category_id IS NULL';
        } elseif ($categoryIds !== null) {
            [$inCategory, $ids] = ProductCategories::condition($categoryIds);
            $conditions[] = $inCategory;
            $params = [...$params, ...$ids];
        }

        return [$conditions === [] ? '' : 'WHERE ' . implode(' AND ', $conditions), $params];
    }

    /**
     * @param ?int[] $categoryIds only products of these categories; [] = only products without a category; null = all
     * @return array{rows: array<int, array<string,mixed>>, total: int, pages: int, page: int, per_page: int}
     */
    public function list(string $search, int $page, int $perPage = self::PER_PAGE, ?array $categoryIds = null): array
    {
        $perPage = in_array($perPage, self::PER_PAGE_CHOICES, true) ? $perPage : self::PER_PAGE;
        $pdo = Connection::getInstance();
        $products = Connection::getQuotedTableName('products');
        $brands = Connection::getQuotedTableName('brands');
        $categories = Connection::getQuotedTableName('categories');
        $variants = Connection::getQuotedTableName('product_variants');

        [$where, $params] = $this->filter($search, $categoryIds);

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$products} p {$where}");
        $stmt->execute($params);
        $total = (int) $stmt->fetchColumn();

        $pages = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $pages);

        $stmt = $pdo->prepare(
            "SELECT p.id, p.name, p.slug, p.price, p.old_price, p.stock, p.has_options,
                    b.name AS brand_name, c.name AS category_name,
                    (SELECT v.sku FROM {$variants} v WHERE v.product_id = p.id ORDER BY v.sort_order, v.id LIMIT 1) AS sku
               FROM {$products} p
               LEFT JOIN {$brands} b ON b.id = p.brand_id
               LEFT JOIN {$categories} c ON c.id = p.category_id
               {$where}
              ORDER BY p.id DESC
              LIMIT " . $perPage . ' OFFSET ' . (($page - 1) * $perPage)
        );
        $stmt->execute($params);

        return ['rows' => $stmt->fetchAll(\PDO::FETCH_ASSOC), 'total' => $total, 'pages' => $pages, 'page' => $page, 'per_page' => $perPage];
    }

    /** @return array<string,mixed>|null the default variant (no options) of the product */
    public function defaultVariant(int $productId): ?array
    {
        $table = Connection::getQuotedTableName('product_variants');
        $stmt = Connection::getInstance()->prepare("SELECT * FROM {$table} WHERE product_id = ? AND options_hash = ? LIMIT 1");
        $stmt->execute([$productId, sha1('')]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row !== false ? $row : null;
    }

    /** @return array<string,mixed> values of the empty "new product" form */
    public function emptyValues(): array
    {
        return [
            'name' => '', 'slug' => '', 'description' => '', 'meta_title' => '', 'meta_description' => '', 'category_id' => '', 'extra_category_ids' => [], 'brand_id' => '', 'tax_class_id' => '',
            'sku' => '', 'price' => '', 'old_price' => '', 'stock' => '0', 'cost' => '', 'cost_was' => '',
            'weight_kg' => '', 'length_cm' => '', 'width_cm' => '', 'height_cm' => '',
            'weight_kg_unit' => $this->units()->weightUnit(), 'length_cm_unit' => $this->units()->dimensionUnit(), 'width_cm_unit' => $this->units()->dimensionUnit(), 'height_cm_unit' => $this->units()->dimensionUnit(),
            'hs_code' => '', 'origin_country' => '', 'customs_description' => '',
            'promo_hit' => false, 'promo_sale' => false, 'promo_new' => false, 'promo_recommended' => false,
            'translations' => [],
        ];
    }

    /** @return array<string,mixed> values of the form of an existing product */
    public function valuesOf(Product $product): array
    {
        $variant = $this->defaultVariant((int) $product->id);
        $text = fn (mixed $v): string => $v === null ? '' : rtrim(rtrim((string) $v, '0'), '.');
        $cost = $variant !== null ? $this->variants->cost((int) $variant['id']) : '';

        return [
            'name' => (string) $product->name,
            'slug' => (string) $product->slug,
            'description' => ProductDescription::toHtml($product->description),
            'meta_title' => (string) ($product->meta_title ?? ''),
            'meta_description' => (string) ($product->meta_description ?? ''),
            'category_id' => $product->category_id !== null ? (string) $product->category_id : '',
            'extra_category_ids' => array_map('strval', ProductCategories::of((int) $product->id)),
            'brand_id' => $product->brand_id !== null ? (string) $product->brand_id : '',
            'tax_class_id' => $product->tax_class_id !== null ? (string) $product->tax_class_id : '',
            'sku' => $variant !== null ? (string) $variant['sku'] : '',
            'price' => number_format((float) $product->base_price, 2, '.', ''),
            'old_price' => $product->base_old_price !== null ? number_format((float) $product->base_old_price, 2, '.', '') : '',
            'stock' => (string) ($variant !== null ? $this->variants->onHand((int) $variant['id']) : (int) $product->stock),
            'cost' => $cost,
            'cost_was' => $cost,
            // the field names keep the base units; the values are shown in the shop's units (Settings → General → Localization)
            // a small size is shown in the smaller unit (194 g, not 0.194 kg) with its unit selected next to the field
            'weight_kg' => $this->units()->fromBase('weight', $product->weight_kg, $this->units()->friendlyUnit('weight', $product->weight_kg)),
            'length_cm' => $this->units()->fromBase('dimension', $product->length_cm, $this->units()->friendlyUnit('dimension', $product->length_cm)),
            'width_cm' => $this->units()->fromBase('dimension', $product->width_cm, $this->units()->friendlyUnit('dimension', $product->width_cm)),
            'height_cm' => $this->units()->fromBase('dimension', $product->height_cm, $this->units()->friendlyUnit('dimension', $product->height_cm)),
            'weight_kg_unit' => $this->units()->friendlyUnit('weight', $product->weight_kg),
            'length_cm_unit' => $this->units()->friendlyUnit('dimension', $product->length_cm),
            'width_cm_unit' => $this->units()->friendlyUnit('dimension', $product->width_cm),
            'height_cm_unit' => $this->units()->friendlyUnit('dimension', $product->height_cm),
            'hs_code' => (string) ($product->hs_code ?? ''),
            'origin_country' => (string) ($product->origin_country ?? ''),
            'customs_description' => (string) ($product->customs_description ?? ''),
            'promo_hit' => (int) ($product->is_hit ?? 0) === 1,
            'promo_sale' => (int) ($product->is_sale ?? 0) === 1,
            'promo_new' => (int) ($product->is_new ?? 0) === 1,
            'promo_recommended' => (int) ($product->is_recommended ?? 0) === 1,
        ];
    }

    /**
     * Validates the form and saves the product: its data, the option values with price adjustments, the SKUs
     * (with quantities), the static attributes and the filter index - all in ONE transaction.
     *
     * @param array $input raw $_POST
     * @param array{keep_attributes?: bool, validate_only?: bool, brand_pending?: bool} $options for the product import:
     *        keep_attributes = the static attributes of an existing product are not part of the input: leave them as they are;
     *        validate_only   = check the input and return without writing anything (the "valid" key tells the result);
     *        brand_pending   = with validate_only: the brand is not in the dictionary yet and will be created, do not check it
     * @return array{
     *   product: ?Product, errors: array<string,string|array>,  ('translations' holds "<language>.<field>" => {code, params}), values: array<string,mixed>, valid?: bool,
     *   attributes: array{active: array<int,true>, values: array<int,mixed>},
     *   options: array{state: array<int,mixed>, rows: array<string,mixed>, row_errors: array<string,array<string,string>>}
     * }
     */
    public function save(array $input, ?Product $existing = null, array $options = []): array
    {
        $keepAttributes = (bool) ($options['keep_attributes'] ?? false);
        $validateOnly = (bool) ($options['validate_only'] ?? false);
        $brandPending = $validateOnly && (bool) ($options['brand_pending'] ?? false);
        $errors = [];
        $values = $this->normalize($input);
        $ignoreId = $existing !== null ? (int) $existing->id : null;

        $this->validateName($values['name'], $errors);
        $this->validateSlug($values, $ignoreId, $errors);
        $this->validateLength($values['description'], self::DESCRIPTION_MAX, 'description', 'error_product_description_long', $errors);
        $this->validateLength($values['meta_title'], self::META_TITLE_MAX, 'meta_title', 'error_meta_title_long', $errors);
        $this->validateLength($values['meta_description'], self::META_DESCRIPTION_MAX, 'meta_description', 'error_meta_description_long', $errors);
        $this->validateCategory($values, $errors);

        if (!$brandPending) {
            $this->validateBrand($values, $errors);
        }

        $this->validateTaxClass($values, $errors);

        // The texts in the other languages (name, description, SEO); a form without this part leaves the stored ones as they are.
        $translated = $this->translations?->clean(TranslationSchema::PRODUCT, $input['translations'] ?? null) ?? ['rows' => [], 'errors' => []];
        $values['translations'] = $translated['rows'];

        if ($translated['errors'] !== []) {
            $errors['translations'] = $translated['errors'];
        }

        $definitions = $this->attributes->definitions();
        $optionInput = $this->options->parse($input['opt'] ?? null, $definitions);
        $errors += $optionInput['errors'];
        $hasOptions = $optionInput['attrs'] !== [];

        $pricing = $this->validatePricing($values, $errors, $hasOptions);
        $shipping = $this->validateShipping($values, $errors);
        $customs = $this->validateCustoms($values, $errors);

        // A static attribute row of an attribute that is an option now is ignored (an attribute is one or the other).
        $attributeInput = $this->attributes->parse($input['attr'] ?? null, $definitions, array_keys($optionInput['state']));
        $errors += $attributeInput['errors'];

        $combos = [];
        $rows = [];
        $rowErrors = [];

        if ($this->options->countCombinations($optionInput['attrs']) > ProductOptionService::MAX_COMBINATIONS) {
            $errors['variants'] = 'error_product_variants_limit';
        } elseif (!isset($errors['price']) && !array_filter(array_keys($errors), fn ($k) => str_starts_with((string) $k, 'opt'))) {
            $combos = $this->options->combinations($optionInput['attrs']);
            $this->validatePrices($combos, $pricing, $errors);
            $rows = $this->parseRows($input, $values, $combos, $pricing, $hasOptions, $ignoreId, $rowErrors);

            if ($rowErrors !== []) {
                $errors['variants'] = 'error_product_variants_invalid';
            }

            // without options the cost has its own field in the form
            if (!$hasOptions && isset($rowErrors['']['cost'])) {
                $errors['cost'] = $rowErrors['']['cost'];
            }
        }

        $result = [
            'attributes' => ['active' => $attributeInput['active'], 'values' => $attributeInput['values']],
            'options' => ['state' => $optionInput['state'], 'rows' => $this->postedRows($input), 'row_errors' => $rowErrors],
        ];

        if ($errors !== []) {
            return ['product' => null, 'errors' => $errors, 'values' => $values] + $result;
        }

        if ($validateOnly) {
            return ['product' => null, 'errors' => [], 'values' => $values, 'valid' => true] + $result;
        }

        $baseCents = Money::cents((string) $pricing['price']);
        $baseOldCents = $pricing['old_price'] !== null ? Money::cents($pricing['old_price']) : null;

        try {
            $product = TransactionManager::transaction(function () use ($existing, $values, $pricing, $shipping, $customs, $definitions, $attributeInput, $optionInput, $combos, $rows, $baseCents, $baseOldCents, $keepAttributes, $translated) {
                $product = $existing ?? new Product();

                $product->name = $values['name'];
                $product->slug = $values['slug'];
                $product->description = $values['description'] !== '' ? $values['description'] : null;
                $product->meta_title = $values['meta_title'] !== '' ? $values['meta_title'] : null;
                $product->meta_description = $values['meta_description'] !== '' ? $values['meta_description'] : null;
                $product->category_id = $values['category_id_int'];
                $product->brand_id = $values['brand_id_int'];
                $product->tax_class_id = $values['tax_class_id_int'];
                $product->weight_kg = $shipping['weight_kg'];
                $product->length_cm = $shipping['length_cm'];
                $product->width_cm = $shipping['width_cm'];
                $product->height_cm = $shipping['height_cm'];
                $product->hs_code = $customs['hs_code'];
                $product->origin_country = $customs['origin_country'];
                $product->customs_description = $customs['customs_description'];
                $this->applyPromo($product, $values);
                // The price the person entered. price / old_price / stock / has_options are recalculated from the SKUs below.
                $product->base_price = $pricing['price'];
                $product->base_old_price = $pricing['old_price'];

                if ($existing === null) {
                    $product->price = $pricing['price'];
                    $product->old_price = $pricing['old_price'];
                    $product->stock = 0;
                    $product->has_options = 0;
                }

                $product->save();
                $productId = (int) $product->id;
                $extra = $values['extra_category_ids'];
                ProductCategories::save($productId, $extra === null ? null : array_map('intval', $extra), $values['category_id_int']);

                $this->translations?->save(TranslationSchema::PRODUCT, $productId, $translated['rows']);

                $this->variants->sync($productId, $optionInput['attrs'], $combos, $rows, $baseCents, $baseOldCents);

                if (!$keepAttributes) {
                    $this->attributes->save($productId, $definitions, $attributeInput['values']);
                }

                $this->facets->reindex($productId);

                return $product;
            });
        } catch (\RuntimeException | \PDOException $e) {
            $key = $this->duplicateKey($e);

            if ($key !== null) {
                return ['product' => null, 'errors' => [$key[0] => $key[1]], 'values' => $values] + $result;
            }

            throw $e;
        }

        return ['product' => $product, 'errors' => [], 'values' => $values] + $result;
    }

    /** SKU rows of an existing product for the edit form, with the option configuration. */
    public function optionsOf(Product $product): array
    {
        return [
            'state' => $this->options->load((int) $product->id),
            'rows' => $this->variants->formState((int) $product->id),
            'row_errors' => [],
        ];
    }

    /** @return array<string,array{sku: string, stock: string, cost: string, cost_was: string, active: bool}> the variant rows exactly as they were sent */
    private function postedRows(array $input): array
    {
        $rows = [];

        if (is_array($input['var'] ?? null)) {
            foreach ($input['var'] as $key => $item) {
                if (is_array($item) && is_string((string) $key)) {
                    $rows[(string) $key] = [
                        'sku' => is_string($item['sku'] ?? null) ? $item['sku'] : '',
                        'stock' => is_string($item['stock'] ?? null) ? $item['stock'] : '',
                        'cost' => is_string($item['cost'] ?? null) ? $item['cost'] : '',
                        'cost_was' => is_string($item['cost_was'] ?? null) ? $item['cost_was'] : '',
                        'active' => ($item['active'] ?? '') === '1',
                    ];
                }
            }
        }

        return $rows;
    }

    /**
     * Price of every SKU = base price + adjustments; it must stay between 0 and the largest DECIMAL(12,2).
     *
     * @param array<int, array{delta: int}> $combos
     */
    private function validatePrices(array $combos, array $pricing, array &$errors): void
    {
        if ($pricing['price'] === null) {
            return;
        }

        $base = Money::cents($pricing['price']);

        foreach ($combos as $combo) {
            $cents = $base + $combo['delta'];

            if ($cents < 0 || $cents > Money::MAX_CENTS) {
                $errors['variants'] = 'error_product_variant_price_range';

                return;
            }
        }
    }

    /**
     * Quantity, code and active flag of every SKU. A product without options has one default SKU (empty key) that is
     * edited with the price fields of the form.
     *
     * @param array<int, array{key: string, hash: string}> $combos
     * @param array<string,array<string,string>> $rowErrors combination key => field => translation key
     * @return array<string, array{sku: ?string, stock: int, cost: ?string, active: bool}>
     */
    private function parseRows(array $input, array $values, array $combos, array $pricing, bool $hasOptions, ?int $productId, array &$rowErrors): array
    {
        $var = is_array($input['var'] ?? null) ? $input['var'] : [];
        $rows = [];
        $seen = [];
        $hashes = [];

        foreach ($combos as $combo) {
            $hashes[$combo['hash']] = true;
        }

        foreach ($combos as $combo) {
            $key = $combo['key'];

            if (!$hasOptions) {
                $item = ['sku' => $values['sku'], 'stock' => (string) $pricing['stock'], 'cost' => $values['cost'], 'cost_was' => $values['cost_was'], 'active' => '1'];
            } else {
                $item = is_array($var[$key] ?? null) ? $var[$key] : ['sku' => '', 'stock' => '0', 'active' => '1'];
            }

            $sku = is_string($item['sku'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $item['sku']) ?? '') : '';
            $stock = is_string($item['stock'] ?? null) ? trim($item['stock']) : '';
            $row = ['sku' => null, 'stock' => 0, 'cost' => null, 'active' => ($item['active'] ?? '') === '1'];

            // '' = the cost is unknown; null = leave it (not sent, or not changed in the form)
            if (is_string($item['cost'] ?? null)) {
                $cost = Money::clean($item['cost']);
                $was = is_string($item['cost_was'] ?? null) ? Money::clean($item['cost_was']) : null;

                if ($cost !== '' && !CostService::isValid($cost)) {
                    $rowErrors[$key]['cost'] = 'error_cost_invalid';
                } elseif ($cost !== $was) {
                    $row['cost'] = $cost;
                }
            }

            if ($sku !== '') {
                if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._\-]{0,' . (self::SKU_MAX - 1) . '}$/', $sku)) {
                    $rowErrors[$key]['sku'] = 'error_product_sku_invalid';
                } elseif (isset($seen[mb_strtolower($sku, 'UTF-8')])) {
                    $rowErrors[$key]['sku'] = 'error_product_sku_taken';
                } else {
                    $seen[mb_strtolower($sku, 'UTF-8')] = true;
                    $row['sku'] = $sku;
                }
            }

            if ($stock !== '') {
                if (preg_match('/^\d{1,9}$/', $stock)) {
                    $row['stock'] = (int) $stock;
                } else {
                    $rowErrors[$key]['stock'] = 'error_product_stock_invalid';
                }
            }

            $rows[$key] = $row;
        }

        // A code is taken when another product (or an SKU of this product that is not kept) has it.
        $owners = $this->variants->skuOwners(array_values(array_filter(array_column($rows, 'sku'))));

        foreach ($rows as $key => $row) {
            if ($row['sku'] === null) {
                continue;
            }

            $owner = $owners[mb_strtolower($row['sku'], 'UTF-8')] ?? null;

            if ($owner !== null && !($productId !== null && $owner['product_id'] === $productId && isset($hashes[$owner['options_hash']]))) {
                $rowErrors[$key]['sku'] = 'error_product_sku_taken';
            }
        }

        return $rows;
    }

    /**
     * @return ?string translation key of the reason why the product was not deleted; null = deleted
     */
    public function delete(Product $product, ProductImageService $images): ?string
    {
        $id = (int) $product->id;
        $names = array_map(fn ($image) => (string) $image->filename, $images->list($id));

        try {
            $product->delete();
        } catch (\RuntimeException) {
            // Ordered products are kept (order_items refer to them).
            return 'error_product_in_orders';
        }

        foreach ($names as $name) {
            $images->deleteFiles($name);
        }

        return null;
    }

    /**
     * Cleans the raw input: only known fields, only strings, trimmed, line endings and control characters normalised.
     *
     * @return array<string,mixed>
     */
    private function normalize(array $input): array
    {
        $text = fn (string $key): string => is_string($input[$key] ?? null) && mb_check_encoding($input[$key], 'UTF-8') ? $input[$key] : '';
        $singleLine = fn (string $v): string => trim(preg_replace('/\s+/u', ' ', $v) ?? $v);

        $description = ProductDescription::sanitize($text('description'));

        $id = function (string $raw): ?int {
            return ctype_digit($raw) && $raw !== '' && strlen($raw) <= 18 && (int) $raw > 0 ? (int) $raw : null;
        };

        $categoryRaw = trim($text('category_id'));
        $brandRaw = trim($text('brand_id'));
        $taxClassRaw = trim($text('tax_class_id'));

        return [
            'name' => $singleLine($text('name')),
            'slug' => mb_strtolower($singleLine($text('slug')), 'UTF-8'),
            'description' => $description,
            'meta_title' => $singleLine($text('meta_title')),
            'meta_description' => $singleLine($text('meta_description')),
            'category_id' => $categoryRaw,
            'category_id_int' => $id($categoryRaw),
            // null = the form or the caller did not send the field: the stored ones stay
            'extra_category_ids' => is_array($input['extra_category_ids'] ?? null)
                ? array_values(array_unique(array_filter($input['extra_category_ids'], static fn (mixed $v): bool => is_string($v) && $v !== '')))
                : null,
            'brand_id' => $brandRaw,
            'brand_id_int' => $id($brandRaw),
            'tax_class_id' => $taxClassRaw,
            'tax_class_id_int' => $id($taxClassRaw),
            'sku' => $singleLine($text('sku')),
            'price' => Money::clean($singleLine($text('price'))),
            'old_price' => Money::clean($singleLine($text('old_price'))),
            'stock' => $singleLine($text('stock')),
            // null = the form or the caller did not send the field: the stored cost stays
            'cost' => is_string($input['cost'] ?? null) ? Money::clean($singleLine($text('cost'))) : null,
            'cost_was' => Money::clean($singleLine($text('cost_was'))),
            'weight_kg' => $singleLine($text('weight_kg')),
            'length_cm' => $singleLine($text('length_cm')),
            'width_cm' => $singleLine($text('width_cm')),
            'height_cm' => $singleLine($text('height_cm')),
            'weight_kg_unit' => $singleLine($text('weight_kg_unit')),
            'length_cm_unit' => $singleLine($text('length_cm_unit')),
            'width_cm_unit' => $singleLine($text('width_cm_unit')),
            'height_cm_unit' => $singleLine($text('height_cm_unit')),
            'hs_code' => $singleLine($text('hs_code')),
            'origin_country' => strtoupper($singleLine($text('origin_country'))),
            'customs_description' => $singleLine($text('customs_description')),
            'promo_hit' => ($input['promo_hit'] ?? '') === '1',
            'promo_sale' => ($input['promo_sale'] ?? '') === '1',
            'promo_new' => ($input['promo_new'] ?? '') === '1',
            'promo_recommended' => ($input['promo_recommended'] ?? '') === '1',
        ];
    }

    /**
     * Promotion flags (Hit / Sale / New / Recommended). promo_at (the "latest flagged" order of the home carousels)
     * is set when a flag is switched on and cleared when no flag is left.
     */
    private function applyPromo(Product $product, array $values): void
    {
        $before = [(int) ($product->is_hit ?? 0), (int) ($product->is_sale ?? 0), (int) ($product->is_new ?? 0), (int) ($product->is_recommended ?? 0)];
        $after = [(int) $values['promo_hit'], (int) $values['promo_sale'], (int) $values['promo_new'], (int) $values['promo_recommended']];
        $switchedOn = false;

        foreach ($after as $i => $flag) {
            $switchedOn = $switchedOn || ($flag === 1 && $before[$i] === 0);
        }

        $product->is_hit = $after[0];
        $product->is_sale = $after[1];
        $product->is_new = $after[2];
        $product->is_recommended = $after[3];

        if (array_sum($after) === 0) {
            $product->promo_at = null;
        } elseif ($switchedOn || empty($product->promo_at)) {
            $product->promo_at = date('Y-m-d H:i:s');
        }
    }

    private function validateName(string $name, array &$errors): void
    {
        if ($name === '') {
            $errors['name'] = 'error_product_name_required';
        } elseif (preg_match('/[\p{C}]/u', $name)) {
            $errors['name'] = 'error_product_name_invalid';
        } elseif (mb_strlen($name) < self::NAME_MIN) {
            $errors['name'] = 'error_product_name_short';
        } elseif (mb_strlen($name) > self::NAME_MAX) {
            $errors['name'] = 'error_product_name_long';
        }
    }

    private function validateSlug(array &$values, ?int $ignoreId, array &$errors): void
    {
        if ($values['slug'] === '') {
            if (isset($errors['name'])) {
                return;
            }

            $values['slug'] = $this->uniqueSlug(Slugger::slug($values['name'], self::SLUG_MAX), $ignoreId);

            return;
        }

        if (mb_strlen($values['slug']) > self::SLUG_MAX) {
            $errors['slug'] = 'error_slug_long';
        } elseif (!preg_match('/^[\p{L}\p{N}]+(?:-[\p{L}\p{N}]+)*$/u', $values['slug'])) {
            $errors['slug'] = 'error_slug_invalid';
        } elseif ($this->slugExists($values['slug'], $ignoreId)) {
            $errors['slug'] = 'error_product_slug_taken';
        }
    }

    private function validateLength(string $value, int $max, string $field, string $key, array &$errors): void
    {
        if (mb_strlen($value) > $max) {
            $errors[$field] = $key;
        }
    }

    /** The category is optional; when it is sent it must exist. */
    private function validateCategory(array $values, array &$errors): void
    {
        $extra = $values['extra_category_ids'] ?? [];

        if (count($extra) > ProductCategories::MAX) {
            $errors['extra_category_ids'] = 'error_product_category_invalid';
        } else {
            foreach ($extra as $id) {
                if (!ctype_digit($id) || strlen($id) > 18 || Category::find((int) $id) === null) {
                    $errors['extra_category_ids'] = 'error_product_category_invalid';
                }
            }
        }

        if ($values['category_id'] === '') {
            return;
        }

        if ($values['category_id_int'] === null || Category::find($values['category_id_int']) === null) {
            $errors['category_id'] = 'error_product_category_invalid';
        }
    }

    /** The tax class is optional: empty = the default class of the shop. */
    private function validateTaxClass(array $values, array &$errors): void
    {
        if ($values['tax_class_id'] !== '' && ($values['tax_class_id_int'] === null || $this->taxClasses === null || !$this->taxClasses->exists($values['tax_class_id_int']))) {
            $errors['tax_class_id'] = 'error_product_tax_class_invalid';
        }
    }

    /** The brand is required. */
    private function validateBrand(array $values, array &$errors): void
    {
        if ($values['brand_id'] === '') {
            $errors['brand_id'] = 'error_product_brand_required';
        } elseif ($values['brand_id_int'] === null || !$this->brands->existsId($values['brand_id_int'])) {
            $errors['brand_id'] = 'error_product_brand_invalid';
        }
    }

    /**
     * Price, old price and stock. The old price is the crossed-out one: it must be greater than the price.
     *
     * @return array{price: ?string, old_price: ?string, stock: int}
     */
    /** How many decimals a price may have: the shop currency decides. */
    private function priceDecimals(): int
    {
        return $this->currencies?->current()->decimals ?? 2;
    }

    private function validatePricing(array $values, array &$errors, bool $hasOptions): array
    {
        $price = null;
        $oldPrice = null;
        $stock = 0;

        if ($values['price'] === '') {
            $errors['price'] = 'error_product_price_required';
        } elseif (!preg_match(Money::pattern($this->priceDecimals()), $values['price'])) {
            $errors['price'] = 'error_product_price_invalid';
        } else {
            $price = $this->decimal($values['price'], 2);
        }

        if ($values['old_price'] !== '') {
            if (!preg_match(Money::pattern($this->priceDecimals()), $values['old_price'])) {
                $errors['old_price'] = 'error_product_old_price_invalid';
            } else {
                $oldPrice = $this->decimal($values['old_price'], 2);

                if ($price !== null && (float) $oldPrice <= (float) $price) {
                    $errors['old_price'] = 'error_product_old_price_low';
                }
            }
        }

        // With options the quantity belongs to every SKU, not to the product.
        if (!$hasOptions && $values['stock'] !== '') {
            if (!preg_match('/^\d{1,9}$/', $values['stock'])) {
                $errors['stock'] = 'error_product_stock_invalid';
            } else {
                $stock = (int) $values['stock'];
            }
        }

        return ['price' => $price, 'old_price' => $oldPrice, 'stock' => $stock];
    }

    /**
     * Weight and dimensions typed in the shop's units, converted to kg / cm. An empty field means "not set" (NULL); zero is not a valid size.
     *
     * @return array{weight_kg: ?string, length_cm: ?string, width_cm: ?string, height_cm: ?string}
     */
    private function validateShipping(array $values, array &$errors): array
    {
        $rules = ['weight_kg' => ['weight', 'error_product_weight_invalid'], 'length_cm' => ['dimension', 'error_product_dimension_invalid'],
            'width_cm' => ['dimension', 'error_product_dimension_invalid'], 'height_cm' => ['dimension', 'error_product_dimension_invalid']];
        $result = [];

        foreach ($rules as $field => [$kind, $error]) {
            $result[$field] = null;

            if ($values[$field] === '') {
                continue;
            }

            // the unit chosen next to the field; a form that sent none (an old one) means the shop's unit
            $unit = (string) ($values[$field . '_unit'] ?? '');

            if ($unit !== '' && !$this->units()->isUnit($kind, $unit)) {
                $errors[$field] = 'error_unit_invalid';
                continue;
            }

            $base = $this->units()->toBase($kind, $values[$field], $unit !== '' ? $unit : null);

            if ($base === null) {
                $errors[$field] = $error;
            } else {
                $result[$field] = $base;
            }
        }

        return $result;
    }

    /**
     * Customs data of the product (used by international carriers for the commercial invoice). Every field is optional:
     * an empty one is NULL. The HS code is kept as digits only (the dots and spaces people type are dropped).
     *
     * @return array{hs_code: ?string, origin_country: ?string, customs_description: ?string}
     */
    private function validateCustoms(array $values, array &$errors): array
    {
        $result = ['hs_code' => null, 'origin_country' => null, 'customs_description' => null];
        $hs = preg_replace('/[\s.\-]/u', '', (string) $values['hs_code']) ?? '';

        if ($hs !== '') {
            if (preg_match('/^\d{6,12}$/', $hs)) {
                $result['hs_code'] = $hs;
            } else {
                $errors['hs_code'] = 'error_product_hs_code_invalid';
            }
        }

        if ($values['origin_country'] !== '') {
            if (\App\Delivery\IsoCountries::isValid($values['origin_country'])) {
                $result['origin_country'] = $values['origin_country'];
            } else {
                $errors['origin_country'] = 'error_product_origin_invalid';
            }
        }

        if ($values['customs_description'] !== '') {
            if (mb_strlen($values['customs_description']) > self::CUSTOMS_DESCRIPTION_MAX) {
                $errors['customs_description'] = 'error_product_customs_description_long';
            } else {
                $result['customs_description'] = $values['customs_description'];
            }
        }

        return $result;
    }

    private function units(): MeasureUnits
    {
        return $this->units ??= new MeasureUnits();
    }

    /** "12,5" -> "12.50" (already validated: digits with an optional separator). */
    private function decimal(string $raw, int $scale): string
    {
        return number_format((float) str_replace(',', '.', $raw), $scale, '.', '');
    }

    private function uniqueSlug(string $base, ?int $ignoreId): string
    {
        $base = $base !== '' ? $base : 'product';
        $slug = $base;

        for ($i = 2; $this->slugExists($slug, $ignoreId); $i++) {
            $suffix = '-' . $i;
            $slug = substr($base, 0, self::SLUG_MAX - strlen($suffix)) . $suffix;
        }

        return $slug;
    }

    private function slugExists(string $slug, ?int $ignoreId): bool
    {
        // The column collation ignores case and accents, so "Phone" and "phone" are the same slug.
        $query = Product::where('slug', '=', $slug);

        if ($ignoreId !== null) {
            $query->where('id', '<>', $ignoreId);
        }

        return $query->count() > 0;
    }

    /** @return ?array{0: string, 1: string} [field, translation key] of a UNIQUE violation */
    private function duplicateKey(\Throwable $e): ?array
    {
        $previous = $e instanceof \PDOException ? $e : $e->getPrevious();

        if (!$previous instanceof \PDOException || (int) ($previous->errorInfo[1] ?? 0) !== 1062) {
            return null;
        }

        $message = (string) ($previous->errorInfo[2] ?? '');

        return match (true) {
            str_contains($message, 'products_slug_unique') => ['slug', 'error_product_slug_taken'],
            str_contains($message, 'product_variants_sku_unique') => ['variants', 'error_product_variants_invalid'],
            default => null,
        };
    }
}
