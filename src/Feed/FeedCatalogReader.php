<?php

declare(strict_types=1);

namespace App\Feed;

use App\Translation\TranslationRepository;
use App\Translation\TranslationSchema;
use CoreCommerce\Core\Database\Connection;

/**
 * Reads the catalogue of the shop for the price-list plugins (Hotline, Google Merchant, Prom): one reader, so a fix
 * of a query is made once. Read only; the plugins know the core, the core does not know the plugins.
 * Every product has at least one SKU (product_variants); prices are already in the currency of the site.
 *
 * A plugin that needs one more column of `products` overrides extraColumns() and extraFields().
 *
 * The texts are in the main language of the shop. For a feed in another language call withLocale('de') first: names,
 * descriptions, brands, categories, attributes and values come translated, a missing translation stays in the main
 * language. Pass null (not the code of the main language) for the main language.
 */
class FeedCatalogReader
{
    private ?string $locale = null;

    /** A copy of this reader that gives the texts in this language; this reader stays as it is. */
    public function withLocale(?string $locale): static
    {
        $reader = clone $this;
        $reader->locale = $locale !== null && TranslationSchema::isLocale($locale) ? $locale : null;

        return $reader;
    }

    /**
     * The address of a shop page in the language of this reader, for links inside a feed: path('/products/x') is
     * '/de/products/x' for a German reader and stays as it is for the main language.
     */
    public function path(string $path): string
    {
        if ($this->locale === null) {
            return $path;
        }

        return \CoreCommerce\Core\Application::getInstance()->getContainer()->make(\App\Http\LocaleUrl::class)->add($path, $this->locale);
    }

    /**
     * The next products after $afterId with everything the feed needs.
     *
     * @return array<int,array<string,mixed>> each: id, name, slug, description, category_id, has_options, brand,
     *   variants[] (id, sku, price, old_price, stock, options[] = {attribute_id, name, unit, value_id, label}),
     *   images[] (file names, the main one first), attributes[] (static ones: id, name, unit, values[] = {id, label})
     */
    public function chunk(int $afterId, int $limit): array
    {
        $pdo = Connection::getInstance();
        $stmt = $pdo->prepare(
            'SELECT p.id, p.name, p.slug, p.description, p.category_id, p.has_options, p.brand_id AS brand_key' . $this->extraColumns() . ', b.name AS brand FROM ' . $this->t('products') . ' p LEFT JOIN ' . $this->t('brands') . ' b ON b.id = p.brand_id WHERE p.id > ? ORDER BY p.id LIMIT ' . max(1, min(1000, $limit))
        );
        $stmt->execute([$afterId]);
        $products = [];
        $brandIds = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $brandIds[(int) $row['id']] = (int) ($row['brand_key'] ?? 0);
            unset($row['brand_key']);
            $products[(int) $row['id']] = [
                'id' => (int) $row['id'], 'name' => (string) $row['name'], 'slug' => (string) $row['slug'], 'description' => (string) ($row['description'] ?? ''),
                'category_id' => $row['category_id'] === null ? null : (int) $row['category_id'], 'has_options' => (bool) $row['has_options'],
                'brand' => $row['brand'] === null ? null : (string) $row['brand'], 'variants' => [], 'images' => [], 'attributes' => [],
            ] + $this->extraFields($row);
        }

        if ($products === []) {
            return [];
        }

        $ids = array_keys($products);
        $in = implode(',', array_fill(0, count($ids), '?'));

        $variants = $pdo->prepare('SELECT id, product_id, sku, price, old_price, stock FROM ' . $this->t('product_variants') . " WHERE product_id IN ({$in}) AND is_active = 1 ORDER BY product_id, sort_order, id");
        $variants->execute($ids);
        $variantIndex = [];

        foreach ($variants->fetchAll(\PDO::FETCH_ASSOC) as $v) {
            $variantIndex[(int) $v['id']] = [$v['product_id'], count($products[(int) $v['product_id']]['variants'])];
            $products[(int) $v['product_id']]['variants'][] = [
                'id' => (int) $v['id'], 'sku' => (string) $v['sku'], 'price' => (string) $v['price'], 'old_price' => $v['old_price'] === null ? null : (string) $v['old_price'],
                'stock' => (int) $v['stock'], 'options' => [],
            ];
        }

        $options = $pdo->prepare(
            'SELECT o.variant_id, a.id AS attribute_id, a.name, a.unit, av.id AS value_id, av.label FROM ' . $this->t('variant_option_values') . ' o JOIN ' . $this->t('attributes') . ' a ON a.id = o.attribute_id JOIN ' . $this->t('attribute_values') . " av ON av.id = o.value_id WHERE o.product_id IN ({$in}) ORDER BY a.sort_order, a.id"
        );
        $options->execute($ids);

        foreach ($options->fetchAll(\PDO::FETCH_ASSOC) as $o) {
            if (!isset($variantIndex[(int) $o['variant_id']])) {
                continue;
            }

            [$productId, $position] = $variantIndex[(int) $o['variant_id']];
            $products[(int) $productId]['variants'][$position]['options'][] = [
                'attribute_id' => (int) $o['attribute_id'], 'name' => (string) $o['name'], 'unit' => $o['unit'] === null ? null : (string) $o['unit'], 'value_id' => (int) $o['value_id'], 'label' => (string) $o['label'],
            ];
        }

        $images = $pdo->prepare('SELECT product_id, filename FROM ' . $this->t('product_images') . " WHERE product_id IN ({$in}) ORDER BY product_id, is_main DESC, sort_order, id");
        $images->execute($ids);

        foreach ($images->fetchAll(\PDO::FETCH_ASSOC) as $img) {
            $products[(int) $img['product_id']]['images'][] = (string) $img['filename'];
        }

        $this->staticAttributes($products, $ids, $in);

        if ($this->locale !== null) {
            $this->translate($products, $brandIds);
        }

        return array_values($products);
    }

    public function count(): int
    {
        return (int) Connection::getInstance()->query('SELECT COUNT(*) FROM ' . $this->t('products'))->fetchColumn();
    }

    /** @return array<int,array{id:int,name:string,parent_id:?int}> */
    public function categories(): array
    {
        $rows = Connection::getInstance()->query('SELECT id, name, parent_id FROM ' . $this->t('categories') . ' ORDER BY name')->fetchAll(\PDO::FETCH_ASSOC);

        $rows = $this->translatedRows($rows, TranslationSchema::CATEGORY);

        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'parent_id' => $r['parent_id'] === null || (int) $r['parent_id'] === 0 ? null : (int) $r['parent_id']], $rows);
    }

    /** @return array<int,array{id:int,name:string,type:string,unit:?string}> */
    public function attributes(): array
    {
        $rows = Connection::getInstance()->query('SELECT id, name, type, unit FROM ' . $this->t('attributes') . ' ORDER BY sort_order, name')->fetchAll(\PDO::FETCH_ASSOC);

        $rows = $this->translatedRows($rows, TranslationSchema::ATTRIBUTE);

        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'type' => (string) $r['type'], 'unit' => $r['unit'] === null ? null : (string) $r['unit']], $rows);
    }

    /**
     * Puts the translated texts over the main-language ones. A new repository every time: a feed goes through the whole
     * catalogue, so nothing is kept between the chunks.
     *
     * @param array<int,array<string,mixed>> $products by id
     * @param array<int,int> $brandIds product id => brand id (0 = none)
     */
    private function translate(array &$products, array $brandIds): void
    {
        $attributeIds = [];
        $valueIds = [];

        foreach ($products as $product) {
            foreach ($product['attributes'] as $attribute) {
                $attributeIds[] = $attribute['id'];
                array_push($valueIds, ...array_filter(array_column($attribute['values'], 'id')));
            }

            foreach ($product['variants'] as $variant) {
                array_push($attributeIds, ...array_column($variant['options'], 'attribute_id'));
                array_push($valueIds, ...array_column($variant['options'], 'value_id'));
            }
        }

        $repository = new TranslationRepository();
        $locale = (string) $this->locale;
        $own = $repository->findMany(TranslationSchema::PRODUCT, array_keys($products), $locale);
        $brands = $repository->findMany(TranslationSchema::BRAND, $brandIds, $locale);
        $names = $repository->findMany(TranslationSchema::ATTRIBUTE, $attributeIds, $locale);
        $labels = $repository->findMany(TranslationSchema::ATTRIBUTE_VALUE, $valueIds, $locale);

        foreach ($products as $id => &$product) {
            $product['name'] = $own[$id]['name'] ?? $product['name'];
            $product['description'] = $own[$id]['description'] ?? $product['description'];
            $product['brand'] = $brands[$brandIds[$id]]['name'] ?? $product['brand'];

            foreach ($product['variants'] as &$variant) {
                foreach ($variant['options'] as &$option) {
                    $option['name'] = $names[$option['attribute_id']]['name'] ?? $option['name'];
                    $option['unit'] = $names[$option['attribute_id']]['unit'] ?? $option['unit'];
                    $option['label'] = $labels[$option['value_id']]['label'] ?? $option['label'];
                }

                unset($option);
            }

            unset($variant);

            foreach ($product['attributes'] as &$attribute) {
                $attribute['name'] = $names[$attribute['id']]['name'] ?? $attribute['name'];
                $attribute['unit'] = $names[$attribute['id']]['unit'] ?? $attribute['unit'];

                foreach ($attribute['values'] as &$value) {
                    if ($value['id'] !== null) {
                        $value['label'] = $labels[$value['id']]['label'] ?? $value['label'];
                    }
                }

                unset($value);
            }

            unset($attribute);
        }

        unset($product);
    }

    /**
     * @param array<int,array<string,mixed>> $rows each with id, name and possibly unit
     * @return array<int,array<string,mixed>>
     */
    private function translatedRows(array $rows, string $entity): array
    {
        if ($this->locale === null) {
            return $rows;
        }

        $texts = (new TranslationRepository())->findMany($entity, array_column($rows, 'id'), $this->locale);

        return array_map(static fn (array $row): array => array_merge($row, array_intersect_key($texts[(int) $row['id']] ?? [], $row)), $rows);
    }

    /** The static attributes of the products: dictionary values, numbers (with the scale of the attribute) and yes/no flags. */
    private function staticAttributes(array &$products, array $ids, string $in): void
    {
        $pdo = Connection::getInstance();
        $add = static function (array &$products, int $productId, array $attr, array $value): void {
            $list = &$products[$productId]['attributes'];

            foreach ($list as &$existing) {
                if ($existing['id'] === $attr['id']) {
                    $existing['values'][] = $value;

                    return;
                }
            }

            unset($existing);
            $list[] = $attr + ['values' => [$value]];
        };

        $choices = $pdo->prepare(
            'SELECT c.product_id, a.id, a.name, a.unit, av.id AS value_id, av.label FROM ' . $this->t('product_attribute_choices') . ' c JOIN ' . $this->t('product_attributes') . ' pa ON pa.product_id = c.product_id AND pa.attribute_id = c.attribute_id AND pa.role = \'static\' JOIN ' . $this->t('attributes') . ' a ON a.id = c.attribute_id JOIN ' . $this->t('attribute_values') . " av ON av.id = c.value_id WHERE c.product_id IN ({$in}) ORDER BY a.sort_order, a.id, av.sort_order"
        );
        $choices->execute($ids);

        foreach ($choices->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $add($products, (int) $r['product_id'], ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'unit' => $r['unit'] === null ? null : (string) $r['unit']], ['id' => (int) $r['value_id'], 'label' => (string) $r['label']]);
        }

        $numbers = $pdo->prepare('SELECT n.product_id, a.id, a.name, a.unit, a.number_scale, n.value FROM ' . $this->t('product_attribute_numbers') . ' n JOIN ' . $this->t('attributes') . " a ON a.id = n.attribute_id WHERE n.product_id IN ({$in}) ORDER BY a.sort_order, a.id");
        $numbers->execute($ids);

        foreach ($numbers->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $add($products, (int) $r['product_id'], ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'unit' => $r['unit'] === null ? null : (string) $r['unit']], ['id' => null, 'label' => number_format((float) $r['value'], (int) $r['number_scale'], '.', '')]);
        }

        $flags = $pdo->prepare('SELECT f.product_id, a.id, a.name, a.unit, f.value FROM ' . $this->t('product_attribute_flags') . ' f JOIN ' . $this->t('attributes') . " a ON a.id = f.attribute_id WHERE f.product_id IN ({$in}) ORDER BY a.sort_order, a.id");
        $flags->execute($ids);

        foreach ($flags->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $add($products, (int) $r['product_id'], ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'unit' => null], ['id' => null, 'label' => (int) $r['value'] === 1 ? 'yes' : 'no', 'flag' => true]);
        }
    }

    /** Extra columns of `products` for chunk(), each with a leading comma, e.g. ', p.weight_kg'. */
    protected function extraColumns(): string
    {
        return '';
    }

    /**
     * What to add to the product array from the extra columns.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    protected function extraFields(array $row): array
    {
        return [];
    }

    protected function t(string $table): string
    {
        return Connection::getQuotedTableName($table);
    }
}
