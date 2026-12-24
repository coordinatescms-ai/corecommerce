<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Product;
use App\Translation\CatalogTranslator;
use App\Translation\TranslatedColumns;
use App\Translation\TranslationSchema;
use App\Translation\TranslationSql;
use CoreCommerce\Core\Database\Connection;

/**
 * Read-only data of the storefront product views: the cards of the lists and the product page
 * (photos, option groups, SKUs with price / old price / quantity, specifications).
 * Prices are DECIMAL strings; the old price counts only when it is greater than the price.
 */
class StorefrontProductService
{
    public function __construct(private ProductDimensionService $dimensions, private CatalogTranslator $translator, private TranslationSql $sql)
    {
    }

    /**
     * Data of the cards of a product list (one query for photos, one for the other data).
     *
     * @param Product[] $products
     * @return array<int,array<string,mixed>>
     */
    public function cards(array $products): array
    {
        // the texts in the language of the visitor (the list is only shown, never saved)
        $products = $this->translator->models(TranslationSchema::PRODUCT, $products);
        $ids = array_map(fn (Product $p) => (int) $p->id, $products);
        $images = $this->mainImages($ids);
        $ranges = $this->priceRanges($ids);
        $cards = [];

        foreach ($products as $product) {
            $id = (int) $product->id;
            $price = (string) $product->price;
            $old = $product->old_price !== null ? (string) $product->old_price : null;
            $hasOptions = (int) $product->has_options === 1;
            $range = $ranges[$id] ?? null;

            $cards[] = [
                'id' => $id,
                'name' => (string) $product->name,
                'slug' => (string) $product->slug,
                'description' => \App\Services\ProductDescription::plain($product->description),
                'price' => $price,
                'old_price' => $this->validOld($price, $old),
                'discount' => $this->discount($price, $old),
                'has_options' => $hasOptions,
                // "from" is shown when the SKUs have different prices
                'from' => $hasOptions && $range !== null && (float) $range['min'] < (float) $range['max'],
                'in_stock' => (int) $product->stock > 0,
                'image' => $images[$id] ?? null,
            ];
        }

        return $cards;
    }

    /**
     * Everything the product page shows.
     *
     * @return array{images: array<int,array{original: string, medium: string, thumb: string}>, brand: ?string, options: array, variants: array, default_variant: ?int, specs: array, has_options: bool}
     */
    public function page(Product $product): array
    {
        $pdo = Connection::getInstance();
        $id = (int) $product->id;
        $imagesTable = Connection::getQuotedTableName('product_images');
        $stmt = $pdo->prepare("SELECT filename FROM {$imagesTable} WHERE product_id = ? ORDER BY is_main DESC, sort_order, id");
        $stmt->execute([$id]);
        $images = array_map(fn (string $name) => [
            'original' => ProductImageProcessor::url($name, 'original'),
            'medium' => ProductImageProcessor::url($name, 'medium'),
            'thumb' => ProductImageProcessor::url($name, 'thumb'),
        ], $stmt->fetchAll(\PDO::FETCH_COLUMN));

        $brand = null;

        if ($product->brand_id !== null) {
            $brands = Connection::getQuotedTableName('brands');
            $tb = $this->sql->for(TranslationSchema::BRAND, 'b', 'bt');
            $stmt = $pdo->prepare("SELECT {$tb->col('name')} FROM {$brands} b {$tb->join()} WHERE b.id = ?");
            $stmt->execute([(int) $product->brand_id]);
            $name = $stmt->fetchColumn();
            $brand = $name === false ? null : (string) $name;
        }

        $options = $this->optionGroups($id);
        $variants = $this->variants($id);

        // Preselected: the cheapest SKU that is in stock, else the cheapest.
        $default = $variants[0]['id'] ?? null;

        foreach ($variants as $variant) {
            if ($variant['stock'] > 0) {
                $default = $variant['id'];
                break;
            }
        }

        return [
            'images' => $images,
            'brand' => $brand,
            'options' => $options,
            'variants' => $variants,
            'default_variant' => $default,
            'specs' => $this->withDimensions($this->specs($id), $product),
            'has_options' => $options !== [],
        ];
    }

    /**
     * One active SKU of the product (for the cart), with a readable label of its options.
     *
     * @return array{id: int, sku: string, price: string, old_price: ?string, stock: int, labels: string[]}|null
     */
    public function variantForCart(int $productId, int $variantId): ?array
    {
        // the cart and the order keep the main language of the shop (App\Cart\CartTranslator translates what is shown)
        foreach ($this->variants($productId) as $variant) {
            if ($variant['id'] === $variantId) {
                return $variant + ['labels' => $this->variantLabels($variantId, false)];
            }
        }

        return null;
    }

    /** The default SKU of a product without options (null when the product has options). */
    public function defaultVariantId(int $productId): ?int
    {
        $table = Connection::getQuotedTableName('product_variants');
        $stmt = Connection::getInstance()->prepare("SELECT id FROM {$table} WHERE product_id = ? AND options_hash = ? AND is_active = 1");
        $stmt->execute([$productId, sha1('')]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** "Colour: White" lines of a SKU. @return string[] */
    public function variantLabels(int $variantId, bool $translated = true): array
    {
        $o = Connection::getQuotedTableName('variant_option_values');
        $a = Connection::getQuotedTableName('attributes');
        $v = Connection::getQuotedTableName('attribute_values');
        $ta = $translated ? $this->sql->for(TranslationSchema::ATTRIBUTE, 'a', 'at') : new TranslatedColumns(TranslationSchema::ATTRIBUTE, 'a', 'at', null);
        $tv = $translated ? $this->sql->for(TranslationSchema::ATTRIBUTE_VALUE, 'v', 'vt') : new TranslatedColumns(TranslationSchema::ATTRIBUTE_VALUE, 'v', 'vt', null);
        $stmt = Connection::getInstance()->prepare(
            "SELECT {$ta->col('name')} AS name, {$tv->col('label')} AS label FROM {$o} o JOIN {$a} a ON a.id = o.attribute_id{$ta->join()}
              JOIN {$v} v ON v.id = o.value_id AND v.attribute_id = o.attribute_id{$tv->join()}
              WHERE o.variant_id = ? ORDER BY o.attribute_id"
        );
        $stmt->execute([$variantId]);

        return array_map(fn (array $row) => $row['name'] . ': ' . $row['label'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function discount(string $price, ?string $old): ?int
    {
        if ($old === null || (float) $old <= (float) $price || (float) $old <= 0) {
            return null;
        }

        return max(1, (int) round(((float) $old - (float) $price) / (float) $old * 100));
    }

    private function validOld(string $price, ?string $old): ?string
    {
        return $old !== null && (float) $old > (float) $price ? $old : null;
    }

    /**
     * Active SKUs: id, sku, key ("attr:value|attr:value"), price, old price (only when higher), discount, stock.
     *
     * @return array<int,array{id: int, sku: string, key: string, price: string, old_price: ?string, discount: ?int, stock: int}>
     */
    private function variants(int $productId): array
    {
        $pdo = Connection::getInstance();
        $variants = Connection::getQuotedTableName('product_variants');
        $options = Connection::getQuotedTableName('variant_option_values');
        $stmt = $pdo->prepare("SELECT id, sku, price, old_price, stock FROM {$variants} WHERE product_id = ? AND is_active = 1 ORDER BY price, sort_order, id");
        $stmt->execute([$productId]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $stmt = $pdo->prepare("SELECT variant_id, attribute_id, value_id FROM {$options} WHERE product_id = ? ORDER BY attribute_id");
        $stmt->execute([$productId]);
        $pairs = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$variantId, $attributeId, $valueId]) {
            $pairs[(int) $variantId][] = $attributeId . ':' . $valueId;
        }

        $out = [];

        foreach ($rows as $row) {
            $price = (string) $row['price'];
            $old = $row['old_price'] !== null ? (string) $row['old_price'] : null;
            $out[] = [
                'id' => (int) $row['id'],
                'sku' => (string) $row['sku'],
                'key' => implode('|', $pairs[(int) $row['id']] ?? []),
                'price' => $price,
                'old_price' => $this->validOld($price, $old),
                'discount' => $this->discount($price, $old),
                'stock' => (int) $row['stock'],
            ];
        }

        return $out;
    }

    /**
     * Option attributes of the product with the offered values that have an active SKU.
     *
     * @return array<int,array{id: int, name: string, values: array<int,array{id: int, label: string, swatch: ?string}>}>
     */
    private function optionGroups(int $productId): array
    {
        $pdo = Connection::getInstance();
        $bindings = Connection::getQuotedTableName('product_attributes');
        $offered = Connection::getQuotedTableName('product_option_values');
        $attributes = Connection::getQuotedTableName('attributes');
        $values = Connection::getQuotedTableName('attribute_values');
        $optionRows = Connection::getQuotedTableName('variant_option_values');
        $variants = Connection::getQuotedTableName('product_variants');

        $ta = $this->sql->for(TranslationSchema::ATTRIBUTE, 'a', 'at');
        $tv = $this->sql->for(TranslationSchema::ATTRIBUTE_VALUE, 'v', 'vt');
        $stmt = $pdo->prepare(
            "SELECT a.id AS attribute_id, {$ta->col('name')} AS attribute_name, v.id AS value_id, {$tv->col('label')} AS label, v.swatch
               FROM {$bindings} b
               JOIN {$attributes} a ON a.id = b.attribute_id{$ta->join()}
               JOIN {$offered} o ON o.product_id = b.product_id AND o.attribute_id = b.attribute_id
               JOIN {$values} v ON v.id = o.value_id AND v.attribute_id = o.attribute_id{$tv->join()}
              WHERE b.product_id = ? AND b.role = 'option'
                AND EXISTS (SELECT 1 FROM {$optionRows} r JOIN {$variants} s ON s.id = r.variant_id
                             WHERE r.product_id = b.product_id AND r.attribute_id = o.attribute_id AND r.value_id = o.value_id AND s.is_active = 1)
              ORDER BY a.id, o.sort_order, v.id"
        );
        $stmt->execute([$productId]);
        $groups = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $attributeId = (int) $row['attribute_id'];
            $groups[$attributeId] ??= ['id' => $attributeId, 'name' => (string) $row['attribute_name'], 'values' => []];
            $groups[$attributeId]['values'][] = ['id' => (int) $row['value_id'], 'label' => (string) $row['label'], 'swatch' => $row['swatch'] !== null ? (string) $row['swatch'] : null];
        }

        return array_values($groups);
    }

    /**
     * Appends the dimensions group (only the filled fields; nothing when none is filled).
     *
     * @param array<int,array{group: ?string, items: array}> $specs
     */
    private function withDimensions(array $specs, Product $product): array
    {
        $items = $this->dimensions->rows([
            'weight_kg' => $product->weight_kg ?? null,
            'length_cm' => $product->length_cm ?? null,
            'width_cm' => $product->width_cm ?? null,
            'height_cm' => $product->height_cm ?? null,
        ]);

        if ($items !== []) {
            $specs[] = ['group' => $this->dimensions->groupTitle(), 'items' => $items];
        }

        return $specs;
    }

    /**
     * Static attributes (specifications) grouped by the attribute group.
     *
     * @return array<int,array{group: ?string, items: array<int,array{name: string, value: string}>}>
     */
    private function specs(int $productId): array
    {
        $pdo = Connection::getInstance();
        $bindings = Connection::getQuotedTableName('product_attributes');
        $attributes = Connection::getQuotedTableName('attributes');
        $groups = Connection::getQuotedTableName('attribute_groups');
        $choices = Connection::getQuotedTableName('product_attribute_choices');
        $numbers = Connection::getQuotedTableName('product_attribute_numbers');
        $flags = Connection::getQuotedTableName('product_attribute_flags');
        $values = Connection::getQuotedTableName('attribute_values');

        $ta = $this->sql->for(TranslationSchema::ATTRIBUTE, 'a', 'at');
        $tg = $this->sql->for(TranslationSchema::ATTRIBUTE_GROUP, 'g', 'gt');
        $tv = $this->sql->for(TranslationSchema::ATTRIBUTE_VALUE, 'v', 'vt');
        $stmt = $pdo->prepare(
            "SELECT a.id, {$ta->col('name')} AS name, a.type, {$ta->col('unit')} AS unit, a.number_scale, {$tg->col('name')} AS group_name, g.sort_order AS group_sort, a.sort_order
               FROM {$bindings} b JOIN {$attributes} a ON a.id = b.attribute_id{$ta->join()} LEFT JOIN {$groups} g ON g.id = a.group_id{$tg->join()}
              WHERE b.product_id = ? AND b.role = 'static'
              ORDER BY g.sort_order IS NULL, g.sort_order, g.name, a.sort_order, a.name, a.id"
        );
        $stmt->execute([$productId]);
        $defs = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $choiceStmt = $pdo->prepare("SELECT c.attribute_id, {$tv->col('label')} FROM {$choices} c JOIN {$values} v ON v.id = c.value_id AND v.attribute_id = c.attribute_id{$tv->join()} WHERE c.product_id = ? ORDER BY v.sort_order, v.label");
        $choiceStmt->execute([$productId]);
        $labels = [];

        foreach ($choiceStmt->fetchAll(\PDO::FETCH_NUM) as [$attributeId, $label]) {
            $labels[(int) $attributeId][] = (string) $label;
        }

        $numberStmt = $pdo->prepare("SELECT attribute_id, value FROM {$numbers} WHERE product_id = ?");
        $numberStmt->execute([$productId]);
        $numberValues = $numberStmt->fetchAll(\PDO::FETCH_KEY_PAIR);

        $flagStmt = $pdo->prepare("SELECT attribute_id, value FROM {$flags} WHERE product_id = ?");
        $flagStmt->execute([$productId]);
        $flagValues = $flagStmt->fetchAll(\PDO::FETCH_KEY_PAIR);

        $result = [];

        foreach ($defs as $def) {
            $id = (int) $def['id'];
            $text = null;

            if ($def['type'] === 'number' && isset($numberValues[$id])) {
                $scale = max(0, min(6, (int) $def['number_scale']));
                $number = number_format((float) $numberValues[$id], $scale, '.', '');
                $text = trim($number . ' ' . (string) ($def['unit'] ?? ''));
            } elseif ($def['type'] === 'boolean' && isset($flagValues[$id])) {
                $text = (int) $flagValues[$id] === 1 ? '1' : '0';   // the view turns it into yes / no
            } elseif (isset($labels[$id])) {
                $text = implode(', ', $labels[$id]);
            }

            if ($text === null || $text === '') {
                continue;
            }

            $group = $def['group_name'] !== null ? (string) $def['group_name'] : null;
            $key = $group ?? '';
            $result[$key] ??= ['group' => $group, 'items' => []];
            $result[$key]['items'][] = ['name' => (string) $def['name'], 'value' => $text, 'boolean' => $def['type'] === 'boolean'];
        }

        return array_values($result);
    }

    /** @param int[] $ids @return array<int,string> product id => URL of the medium copy of the main photo */
    private function mainImages(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $table = Connection::getQuotedTableName('product_images');
        $stmt = Connection::getInstance()->prepare("SELECT product_id, filename FROM {$table} WHERE is_main = 1 AND product_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute($ids);
        $urls = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$productId, $name]) {
            $urls[(int) $productId] = ProductImageProcessor::url((string) $name, 'medium');
        }

        return $urls;
    }

    /** @param int[] $ids @return array<int,array{min: string, max: string}> */
    private function priceRanges(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $table = Connection::getQuotedTableName('product_variants');
        $stmt = Connection::getInstance()->prepare("SELECT product_id, MIN(price), MAX(price) FROM {$table} WHERE is_active = 1 AND product_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ') GROUP BY product_id');
        $stmt->execute($ids);
        $ranges = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$productId, $min, $max]) {
            $ranges[(int) $productId] = ['min' => (string) $min, 'max' => (string) $max];
        }

        return $ranges;
    }
}
