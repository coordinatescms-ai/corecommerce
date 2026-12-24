<?php

declare(strict_types=1);

namespace App\Import;

use App\Inventory\InventoryInterface;
use App\Inventory\StockException;
use App\Models\Product;
use App\Services\BrandService;
use App\Services\ProductService;
use App\Services\VariantService;
use App\Support\Money;
use App\Translation\TranslationForm;
use App\Translation\TranslationSchema;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\TransactionManager;

/**
 * One row of the product CSV: find the product by its SKU and update it, or create it.
 *
 * The rules of a product (name, price, SKU, slug, weight, category ...) are not repeated here: a row is turned into the same
 * input as the product form and goes through ProductService::save(), so an imported product is exactly as valid as a typed one.
 * The quantity is written through the warehouse (InventoryInterface), never to the column directly.
 *
 * An empty cell never changes anything. A new product (a SKU the shop does not have) needs name, price and brand.
 * A SKU that is one of the SKUs of a product with options only gets its quantity: its price is made of the base price and
 * the adjustments of the options, which are edited in the product form.
 *
 * The texts in the other languages of the shop have their own columns: the field and the language code (name_en,
 * description_de, meta_title_pt_br ...). Like every cell, an empty one keeps the text that is already stored.
 */
final class ProductRowImporter
{
    /** The columns of the file in the main language, in the order of the template; see columns() for the whole list. */
    public const COLUMNS = ['sku', 'name', 'price', 'old_price', 'stock', 'category', 'brand', 'description', 'slug', 'weight', 'length', 'width', 'height', 'images', 'meta_title', 'meta_description'];

    /** A SKU that is new needs these. */
    public const REQUIRED_FOR_NEW = ['name', 'price', 'brand'];

    private const SKU_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._\-]{0,' . (ProductService::SKU_MAX - 1) . '}$/';
    private const STOCK_MAX = 999999999;

    /** The field of the product form -> the column of the file it comes from. */
    private const FIELD_COLUMN = [
        'category_id' => 'category', 'brand_id' => 'brand',
        'weight_kg' => 'weight', 'length_cm' => 'length', 'width_cm' => 'width', 'height_cm' => 'height',
    ];

    /** @var array<string, ?int> brand name (lower case) => id, null = not in the dictionary */
    private array $brandIds = [];

    /** @var ?array<string, array{0: string, 1: string}> column => [language, field] */
    private ?array $translationColumns = null;

    public function __construct(
        private ProductService $products,
        private BrandService $brands,
        private VariantService $variants,
        private InventoryInterface $inventory,
        private CategoryResolver $categories,
        private ImportImages $images,
        private ?TranslationForm $translations = null
    ) {
    }

    /** @return list<string> every column the file may hold: the main ones, then those of the other languages */
    public function columns(): array
    {
        return [...self::COLUMNS, ...array_keys($this->translationColumns())];
    }

    /** @return array<string, array{0: string, 1: string}> column => [language, field] */
    private function translationColumns(): array
    {
        if ($this->translationColumns === null) {
            $this->translationColumns = [];

            foreach ($this->translations?->languages() ?? [] as $language) {
                foreach (TranslationSchema::fields(TranslationSchema::PRODUCT) as $field) {
                    $this->translationColumns[$field . '_' . str_replace('-', '_', $language['code'])] = [$language['code'], $field];
                }
            }
        }

        return $this->translationColumns;
    }

    /**
     * @param array<string,string> $row column => text (only the known columns)
     * @param bool $dry true = check only, nothing is written (the preview)
     * @return array{
     *   status: string, sku: string, errors: list<array{column: string, code: string, params: array<string,scalar>}>,
     *   warnings: list<array{column: string, code: string, params: array<string,scalar>}>, new_brand: ?string, images: bool
     * } status: created | updated | skipped | failed
     */
    public function process(array $row, bool $dry, int $importId = 0, int $line = 0): array
    {
        $out = ['status' => 'failed', 'sku' => '', 'errors' => [], 'warnings' => [], 'new_brand' => null, 'images' => false];
        $sku = trim(preg_replace('/\s+/u', ' ', trim($row['sku'] ?? '')) ?? '');
        $out['sku'] = mb_substr($sku, 0, ProductService::SKU_MAX);

        try {
            return $this->handle($row, $sku, $dry, $out, $importId, $line);
        } catch (StockException $e) {
            $this->error($out, 'stock', $e->getMessage(), $e->params());
        } catch (\Throwable $e) {
            // The details go to the log; the person sees a general message (a database text must not reach the page).
            error_log('Product import, SKU ' . $sku . ': ' . $e->getMessage());
            $this->error($out, '', 'import_error_row_failed');
        }

        $out['status'] = 'failed';

        return $out;
    }

    private function handle(array $row, string $sku, bool $dry, array $out, int $importId, int $line): array
    {
        $cell = static fn (string $column): string => trim((string) ($row[$column] ?? ''));

        if ($sku === '') {
            return $this->failed($out, 'sku', 'import_error_sku_required');
        }

        if (!preg_match(self::SKU_PATTERN, $sku)) {
            return $this->failed($out, 'sku', 'error_product_sku_invalid', ['max' => ProductService::SKU_MAX]);
        }

        $variant = $this->findVariant($sku);

        if ($variant !== null && $variant['options_hash'] !== sha1('')) {
            return $this->optionVariant($variant, $row, $dry, $out);
        }

        $product = $variant !== null ? Product::find($variant['product_id']) : null;

        if ($variant !== null && $product === null) {
            return $this->failed($out, 'sku', 'import_error_row_failed');
        }

        $isNew = $product === null;

        if ($isNew) {
            foreach (self::REQUIRED_FOR_NEW as $column) {
                if ($cell($column) === '') {
                    $this->error($out, $column, 'import_error_required');
                }
            }
        }

        $input = $isNew ? $this->products->emptyValues() : $this->existingInput($product);
        $input['sku'] = $sku;

        foreach (['name', 'slug', 'description', 'meta_title', 'meta_description', 'price'] as $column) {
            if ($cell($column) !== '') {
                $input[$column] = $cell($column);
            }
        }

        if ($cell('stock') !== '') {
            $input['stock'] = self::stock($cell('stock'));
        }

        // weight and sizes are typed in the units chosen in Settings -> General (the same as the product form)
        foreach (['weight' => 'weight_kg', 'length' => 'length_cm', 'width' => 'width_cm', 'height' => 'height_cm'] as $column => $field) {
            if ($cell($column) !== '') {
                $input[$field] = $cell($column);
                $input[$field . '_unit'] = '';
            }
        }

        $posted = $this->postedTranslations($row, $product);

        if ($posted !== []) {
            $input['translations'] = $posted;
        }

        $this->oldPrice($input, $cell('old_price'), $cell('price'), $isNew, $out);

        if ($cell('category') !== '') {
            $found = $this->categories->resolve($cell('category'));

            if ($found['error'] !== null) {
                $this->error($out, 'category', $found['error']);
            } else {
                $input['category_id'] = (string) $found['id'];
            }
        }

        $brandPending = false;

        if ($cell('brand') !== '') {
            $name = trim(preg_replace('/\s+/u', ' ', $cell('brand')) ?? '');
            $id = $this->findBrand($name);

            if ($id !== null) {
                $input['brand_id'] = (string) $id;
            } else {
                $out['new_brand'] = $name;
                $problem = $this->brandNameProblem($name);

                if ($problem !== null) {
                    $this->error($out, 'brand', $problem[0], $problem[1]);
                } elseif ($dry || $out['errors'] !== []) {
                    // not created now: a preview writes nothing, and a row with a mistake must not leave a brand behind
                    $brandPending = true;
                } else {
                    $saved = $this->brands->save(['name' => $name]);

                    if ($saved['error'] !== null) {
                        $this->error($out, 'brand', $saved['error'], self::params($saved['error']));
                    } else {
                        $this->brandIds = [];
                        $input['brand_id'] = (string) $this->findBrand($name);
                    }
                }
            }
        }

        $validateOnly = $dry || $out['errors'] !== [];
        $result = $this->products->save($input, $product, ['keep_attributes' => !$isNew, 'validate_only' => $validateOnly, 'brand_pending' => $brandPending]);

        foreach ($result['errors'] as $field => $code) {
            if ($field === 'translations') {
                // "<language>.<field>" => {code, params}: reported under the column of that language
                foreach ((array) $code as $key => $problem) {
                    [$language, $name] = explode('.', (string) $key, 2);
                    $this->error($out, $name . '_' . str_replace('-', '_', $language), (string) $problem['code'], (array) $problem['params']);
                }

                continue;
            }

            if ($field === 'variants') {
                $this->variantErrors($out, (array) ($result['options']['row_errors'] ?? []), $code);

                continue;
            }

            $this->error($out, self::FIELD_COLUMN[$field] ?? $field, $code, self::params($code));
        }

        if ($out['errors'] !== []) {
            $out['status'] = 'failed';

            return $out;
        }

        $saved = $result['product'] ?? null;

        if (!$validateOnly && !$saved instanceof Product) {
            return $this->failed($out, '', 'import_error_row_failed');
        }

        if ($cell('images') !== '') {
            $photos = $this->images->check(ImportImages::split($cell('images')));

            foreach ($photos['warnings'] as $warning) {
                $out['warnings'][] = $warning;
            }

            if ($photos['valid'] !== []) {
                $out['images'] = true;

                // the photos are downloaded later, one by one (see ImportImages); here they only wait in the queue
                if (!$dry && $saved instanceof Product && $importId > 0) {
                    $this->images->schedule($importId, (int) $saved->id, $sku, $line, $photos['valid']);
                }
            }
        }

        $out['status'] = $isNew ? 'created' : 'updated';

        return $out;
    }

    /**
     * A SKU of a product with options: only the quantity is imported.
     *
     * @param array{id: int, product_id: int, options_hash: string} $variant
     */
    private function optionVariant(array $variant, array $row, bool $dry, array $out): array
    {
        $stock = trim((string) ($row['stock'] ?? ''));
        $others = array_filter(array_diff($this->columns(), ['sku', 'stock']), static fn (string $c): bool => trim((string) ($row[$c] ?? '')) !== '');

        if ($stock === '') {
            $this->warn($out, 'stock', 'import_warn_option_variant_nothing');
            $out['status'] = 'skipped';

            return $out;
        }

        $quantity = self::stock($stock);

        if (!preg_match('/^\d{1,9}$/', $quantity) || (int) $quantity > self::STOCK_MAX) {
            return $this->failed($out, 'stock', 'error_product_stock_invalid');
        }

        if ($others !== []) {
            $this->warn($out, '', 'import_warn_option_variant_stock_only');
        }

        if (!$dry) {
            TransactionManager::transaction(function () use ($variant, $quantity): void {
                $this->inventory->setQuantity($variant['id'], (int) $quantity);
                $product = Product::find($variant['product_id']);

                if ($product !== null) {
                    $old = $product->base_old_price;
                    $this->variants->refreshAggregates($variant['product_id'], true, Money::cents((string) $product->base_price), $old !== null ? Money::cents((string) $old) : null);
                }
            });
        }

        $out['status'] = 'updated';

        return $out;
    }

    /**
     * The translations of the row, for the product form: only the languages that have a filled cell; in them an empty
     * cell keeps the stored text (the form saves a language as a whole).
     *
     * @param array<string,string> $row
     * @return array<string, array<string, ?string>>
     */
    private function postedTranslations(array $row, ?Product $product): array
    {
        $cells = [];

        foreach ($this->translationColumns() as $column => [$language, $field]) {
            $text = trim((string) ($row[$column] ?? ''));

            if ($text !== '') {
                $cells[$language][$field] = $text;
            }
        }

        if ($cells === []) {
            return [];
        }

        $stored = $product !== null ? $this->translations->stored(TranslationSchema::PRODUCT, (int) $product->id) : [];

        foreach ($cells as $language => $fields) {
            $cells[$language] = $fields + ($stored[$language] ?? []);
        }

        return $cells;
    }

    /**
     * The values of the product form for an existing product: what is not in the file stays as it is.
     *
     * @return array<string,mixed>
     */
    private function existingInput(Product $product): array
    {
        $values = $this->products->valuesOf($product);

        foreach (['promo_hit', 'promo_sale', 'promo_new', 'promo_recommended'] as $flag) {
            $values[$flag] = $values[$flag] ? '1' : '';
        }

        foreach (['price', 'old_price'] as $price) {
            $values[$price] = self::trimZeros((string) $values[$price]);
        }

        return $values;
    }

    /**
     * "0" or an empty cell with a new price: the crossed-out price goes away when the new price reaches it (the sale is over).
     *
     * @param array<string,mixed> $input
     */
    private function oldPrice(array &$input, string $old, string $price, bool $isNew, array &$out): void
    {
        if ($old !== '') {
            $input['old_price'] = preg_match('/^[0\s.,]+$/', $old) ? '' : $old;

            return;
        }

        if ($isNew || $price === '' || ($input['old_price'] ?? '') === '') {
            return;
        }

        $new = Money::clean($price);
        $current = Money::clean((string) $input['old_price']);

        if (preg_match(Money::pattern(2), $new) && preg_match(Money::pattern(2), $current) && Money::cents($new) >= Money::cents($current)) {
            $input['old_price'] = '';
            $this->warn($out, 'old_price', 'import_warn_old_price_cleared');
        }
    }

    /** "12.0" / "12,00" / "1 200" -> "12" / "12" / "1200"; anything else is left for the validation to refuse. */
    private static function stock(string $value): string
    {
        $value = preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', $value) ?? $value;

        return preg_match('/^(\d+)[.,]0+$/', $value, $m) ? $m[1] : $value;
    }

    /** "199.00" -> "199", "199.50" -> "199.5": a price in a currency without decimals must not be typed with them. */
    private static function trimZeros(string $price): string
    {
        return str_contains($price, '.') ? rtrim(rtrim($price, '0'), '.') : $price;
    }

    /** @return array{id: int, product_id: int, options_hash: string}|null */
    private function findVariant(string $sku): ?array
    {
        $table = Connection::getQuotedTableName('product_variants');
        $stmt = Connection::getInstance()->prepare("SELECT id, product_id, options_hash FROM {$table} WHERE sku = ? LIMIT 1");
        $stmt->execute([$sku]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : ['id' => (int) $row['id'], 'product_id' => (int) $row['product_id'], 'options_hash' => (string) $row['options_hash']];
    }

    private function findBrand(string $name): ?int
    {
        $key = mb_strtolower($name, 'UTF-8');

        if (!array_key_exists($key, $this->brandIds)) {
            $table = Connection::getQuotedTableName('brands');
            $stmt = Connection::getInstance()->prepare("SELECT id FROM {$table} WHERE name = ? LIMIT 1");
            $stmt->execute([$name]);
            $id = $stmt->fetchColumn();
            $this->brandIds[$key] = $id === false ? null : (int) $id;
        }

        return $this->brandIds[$key];
    }

    /** @return array{0: string, 1: array<string,scalar>}|null the same rules as BrandService, so a preview does not promise a brand that cannot be created */
    private function brandNameProblem(string $name): ?array
    {
        if (preg_match('/[\p{C}]/u', $name)) {
            return ['error_brand_name_invalid', []];
        }

        if (mb_strlen($name) < BrandService::NAME_MIN || mb_strlen($name) > BrandService::NAME_MAX) {
            return ['error_brand_name_length', self::params('error_brand_name_length')];
        }

        return null;
    }

    /**
     * The errors of the SKU table of the product form, for the default SKU (its key is empty).
     *
     * @param array<string,array<string,string>> $rowErrors
     */
    private function variantErrors(array &$out, array $rowErrors, string $fallback): void
    {
        $found = false;

        foreach ($rowErrors as $fields) {
            foreach ($fields as $field => $code) {
                $found = true;
                $this->error($out, $field === 'stock' ? 'stock' : 'sku', $code, self::params($code));
            }
        }

        if (!$found) {
            // the unique index of the SKU refused it (two imports at once, or a SKU taken a moment ago)
            $this->error($out, 'sku', $fallback === 'error_product_variants_invalid' ? 'error_product_sku_taken' : $fallback);
        }
    }

    /** @return array<string,scalar> the values of the :placeholders of a message */
    private static function params(string $code): array
    {
        return match ($code) {
            'error_product_name_short' => ['min' => ProductService::NAME_MIN],
            'error_product_name_long' => ['max' => ProductService::NAME_MAX],
            'error_product_description_long' => ['max' => ProductService::DESCRIPTION_MAX],
            'error_product_sku_invalid' => ['max' => ProductService::SKU_MAX],
            'error_slug_long' => ['max' => ProductService::SLUG_MAX],
            'error_meta_title_long' => ['max' => ProductService::META_TITLE_MAX],
            'error_meta_description_long' => ['max' => ProductService::META_DESCRIPTION_MAX],
            'error_brand_name_length' => ['min' => BrandService::NAME_MIN, 'max' => BrandService::NAME_MAX],
            default => [],
        };
    }

    /** @param array<string,scalar> $params */
    private function failed(array $out, string $column, string $code, array $params = []): array
    {
        $this->error($out, $column, $code, $params);
        $out['status'] = 'failed';

        return $out;
    }

    /** One mistake per column: the first one is the useful one. @param array<string,scalar> $params */
    private function error(array &$out, string $column, string $code, array $params = []): void
    {
        foreach ($out['errors'] as $existing) {
            if ($existing['column'] === $column) {
                return;
            }
        }

        $out['errors'][] = ['column' => $column, 'code' => $code, 'params' => $params];
    }

    /** @param array<string,scalar> $params */
    private function warn(array &$out, string $column, string $code, array $params = []): void
    {
        $out['warnings'][] = ['column' => $column, 'code' => $code, 'params' => $params];
    }
}
