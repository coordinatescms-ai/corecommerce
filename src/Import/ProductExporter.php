<?php

declare(strict_types=1);

namespace App\Import;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\BrandService;
use App\Services\ProductAttributeService;
use App\Services\ProductImageProcessor;
use App\Services\ProductService;
use App\Services\VariantService;
use App\Support\MeasureUnits;
use App\Translation\TranslationForm;
use App\Translation\TranslationSchema;
use CoreCommerce\Core\Database\Connection;

/**
 * The products as CSV files in the format of the import (the same columns, ProductRowImporter::columns()), so that an
 * exported file imported back into the same shop changes nothing.
 *
 * A product with options takes one row per active SKU ("group" = its slug); the rows of a product never go to two files.
 * A large catalogue is split: every file stays within the limits of the import (ProductImportService::MAX_BYTES, MAX_ROWS).
 * Photos are written as addresses of this shop; the import skips the ones the product already has.
 */
class ProductExporter
{
    private const BATCH = 200;

    /** @var array<int,string> category id => the text of its cell */
    private array $categoryCells = [];

    /** @var array<int,string> */
    private array $brandNames = [];

    public function __construct(
        private ProductService $products,
        private ProductRowImporter $importer,
        private VariantService $variants,
        private ProductAttributeService $attributes,
        private BrandService $brands,
        private CategoryResolver $categories,
        private MeasureUnits $units,
        private ?TranslationForm $translations = null
    ) {
    }

    /**
     * @param list<int> $productIds
     * @param string $baseUrl the address of the shop, for the photos
     * @return list<string> paths of temporary files, at least one; the caller deletes them
     */
    public function export(array $productIds, string $delimiter, string $baseUrl, int $maxBytes = ProductImportService::MAX_BYTES - 262144, int $maxRows = ProductImportService::MAX_ROWS): array
    {
        $columns = $this->importer->columns();
        $header = CsvText::encode([$columns], $delimiter);
        $comma = $delimiter === ';';
        $definitions = $this->attributes->definitions();
        $codes = $this->attributes->codes();

        foreach ($this->brands->options() as $brand) {
            $this->brandNames[$brand['value']] = $brand['label'];
        }

        $files = [];
        $handle = null;
        $bytes = 0;
        $count = 0;

        $open = static function () use (&$files, &$handle, &$bytes, &$count, $header): void {
            if ($handle !== null) {
                fclose($handle);
            }

            $path = tempnam(sys_get_temp_dir(), 'ccexp');
            $handle = $path !== false ? fopen($path, 'wb') : false;

            if ($handle === false) {
                throw new \RuntimeException('Cannot write a temporary file for the export.');
            }

            $files[] = $path;
            fwrite($handle, $header);
            $bytes = strlen($header);
            $count = 0;
        };
        $open();

        foreach (array_chunk($productIds, self::BATCH) as $batch) {
            foreach ($batch as $id) {
                $product = Product::find((int) $id);

                if ($product === null) {
                    continue;
                }

                $rows = [];

                foreach ($this->rows($product, $definitions, $codes, $comma, rtrim($baseUrl, '/')) as $row) {
                    $rows[] = array_map(static fn (string $column): string => $row[$column] ?? '', $columns);
                }

                if ($rows === []) {
                    continue;
                }

                // without the BOM of encode(): it is only at the start of a file
                $text = substr(CsvText::encode($rows, $delimiter), 3);

                if ($count > 0 && ($bytes + strlen($text) > $maxBytes || $count + count($rows) > $maxRows)) {
                    $open();
                }

                fwrite($handle, $text);
                $bytes += strlen($text);
                $count += count($rows);
            }
        }

        fclose($handle);

        return $files;
    }

    /**
     * @param array<int,array<string,mixed>> $definitions
     * @param array<int,string> $codes attribute id => code
     * @return list<array<string,string>> column => text
     */
    private function rows(Product $product, array $definitions, array $codes, bool $comma, string $baseUrl): array
    {
        $id = (int) $product->id;
        $values = $this->products->valuesOf($product);
        $number = static function (string $text) use ($comma): string {
            if (str_contains($text, '.')) {
                $text = rtrim(rtrim($text, '0'), '.');
            }

            return $comma ? str_replace('.', ',', $text) : $text;
        };

        $row = [
            'name' => $values['name'],
            'category' => $values['category_id'] !== '' ? $this->categoryCell((int) $values['category_id']) : '',
            'extra_categories' => implode('|', array_map(fn (string $c): string => $this->categoryCell((int) $c), $values['extra_category_ids'])),
            'brand' => $values['brand_id'] !== '' ? ($this->brandNames[(int) $values['brand_id']] ?? '') : '',
            'description' => $values['description'],
            'slug' => $values['slug'],
            'meta_title' => $values['meta_title'],
            'meta_description' => $values['meta_description'],
        ];

        // the import reads weight and sizes in the units of the shop
        foreach (['weight' => ['weight', 'weight_kg'], 'length' => ['dimension', 'length_cm'], 'width' => ['dimension', 'width_cm'], 'height' => ['dimension', 'height_cm']] as $column => [$kind, $field]) {
            $row[$column] = $number($this->units->fromBase($kind, $product->{$field}));
        }

        // the main photo first: it stays the main one when the file is imported into another shop
        $images = ProductImage::where('product_id', '=', $id)->orderBy('sort_order')->orderBy('id')->get();
        usort($images, static fn ($a, $b): int => (int) $b->is_main <=> (int) $a->is_main);
        $row['images'] = implode('|', array_map(
            static fn ($image): string => $baseUrl . ProductImageProcessor::url((string) $image->filename, 'original'),
            $images
        ));

        foreach ($this->translations?->stored(TranslationSchema::PRODUCT, $id) ?? [] as $language => $fields) {
            foreach ($fields as $field => $text) {
                $row[$field . '_' . str_replace('-', '_', (string) $language)] = (string) $text;
            }
        }

        $row += $this->attributeCells($id, $definitions, $codes, $comma);
        $variants = $this->variants->formState($id);

        if (!(int) ($product->has_options ?? 0)) {
            return [[
                'sku' => $values['sku'],
                'price' => $number($values['price']),
                'old_price' => $number($values['old_price']),
                'stock' => $values['stock'],
                'cost' => $number($values['cost']),
            ] + $row];
        }

        // the SKU '' is the archived one of the time before the product had options
        unset($variants['']);
        $active = array_filter($variants, static fn (array $v): bool => $v['active']);
        $discount = $product->base_old_price !== null ? (float) $product->base_old_price - (float) $product->base_price : 0.0;
        $prices = $this->skuPrices($id);
        $labels = [];

        foreach ($definitions as $attributeId => $definition) {
            foreach ($definition['values'] ?? [] as $value) {
                $labels[$attributeId][$value['id']] = $value['label'];
            }
        }

        $rows = [];

        // switched off SKUs stay as they are in the shop, the import keeps what the file does not mention
        foreach ($active !== [] ? $active : $variants as $key => $variant) {
            $price = $prices[$variant['id']] ?? '';
            $line = [
                'sku' => $variant['sku'],
                'group' => $values['slug'],
                'price' => $number($price),
                'old_price' => $discount > 0 && $price !== '' ? $number(number_format((float) $price + $discount, 2, '.', '')) : '',
                'stock' => (string) $variant['stock'],
                'cost' => $number((string) $variant['cost']),
            ];

            foreach (explode('|', (string) $key) as $pair) {
                [$attributeId, $valueId] = array_map('intval', explode(':', $pair) + [1 => 0]);

                if (isset($codes[$attributeId], $labels[$attributeId][$valueId])) {
                    $line[CsvText::columnName(ImportVariants::PREFIX . $codes[$attributeId])] = $labels[$attributeId][$valueId];
                }
            }

            $rows[] = $line + $row;
        }

        return $rows;
    }

    /**
     * @param array<int,array<string,mixed>> $definitions
     * @param array<int,string> $codes
     * @return array<string,string>
     */
    private function attributeCells(int $productId, array $definitions, array $codes, bool $comma): array
    {
        $cells = [];
        $values = $this->attributes->valuesOf($productId, $definitions);

        foreach ($this->attributes->staticIds($productId) as $id) {
            if (!isset($values[$id], $definitions[$id], $codes[$id])) {
                continue;
            }

            $type = $definitions[$id]['type'];
            $value = $values[$id];

            if ($type === 'select' || $type === 'multiselect') {
                $labels = array_column($definitions[$id]['values'], 'label', 'id');
                $names = array_map(static fn ($v): string => (string) ($labels[(int) $v] ?? ''), (array) $value);

                // "|" separates the values of a cell: such a value cannot be written, the empty cell keeps the stored one
                if (array_filter($names, static fn (string $n): bool => $n === '' || str_contains($n, '|')) !== []) {
                    continue;
                }

                $text = implode('|', $names);
            } elseif ($type === 'boolean') {
                $text = (int) $value === 1 ? '1' : '0';
            } else {
                $text = (string) $value;

                if (str_contains($text, '.')) {
                    $text = rtrim(rtrim($text, '0'), '.');
                }

                $text = $comma ? str_replace('.', ',', $text) : $text;
            }

            $cells[CsvText::columnName(ImportAttributes::PREFIX . $codes[$id])] = $text;
        }

        return $cells;
    }

    /** The full path of the category when the import finds the same category by it, otherwise its id. */
    private function categoryCell(int $id): string
    {
        if (!isset($this->categoryCells[$id])) {
            static $all = null;
            $all ??= array_column(array_map(static fn ($c): array => [
                'id' => (int) $c->id, 'name' => (string) $c->name, 'parent' => $c->parent_id !== null ? (int) $c->parent_id : null,
            ], Category::all()), null, 'id');

            $names = [];

            for ($current = $id, $depth = 0; $current !== null && isset($all[$current]) && $depth < 20; $current = $all[$current]['parent'], $depth++) {
                array_unshift($names, $all[$current]['name']);
            }

            $path = implode(' > ', $names);
            $same = !preg_match('/[|\n]/', $path) && $this->categories->resolve($path)['id'] === $id;
            $this->categoryCells[$id] = $same ? $path : (string) $id;
        }

        return $this->categoryCells[$id];
    }

    /** @return array<int,string> variant id => price */
    private function skuPrices(int $productId): array
    {
        $table = Connection::getQuotedTableName('product_variants');
        $stmt = Connection::getInstance()->prepare("SELECT id, price FROM {$table} WHERE product_id = ?");
        $stmt->execute([$productId]);

        return array_map('strval', $stmt->fetchAll(\PDO::FETCH_KEY_PAIR));
    }
}
