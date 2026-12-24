<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Category;
use App\Translation\CatalogTranslator;
use App\Translation\TranslationSchema;
use CoreCommerce\Core\Database\Connection;

/**
 * Category carousel of the home page: the categories the manager marked "Show on the home page in the carousel".
 * Order: by the popularity number (bigger first), then the catalog order (by name). The picture is the carousel icon
 * or else the category image. A category without a single product in stock (itself or in its subcategories) is left out.
 */
class CategoryCarouselService
{
    public const LIMIT = 20;

    public function __construct(private CategoryCatalog $catalog, private CatalogTranslator $translator)
    {
    }

    /**
     * @return array<int,array{name: string, url: string, image: string}> image is relative to /uploads/
     */
    public function cards(int $limit = self::LIMIT): array
    {
        $marked = [];

        try {
            $found = $this->translator->models(TranslationSchema::CATEGORY, Category::where('show_in_carousel', '=', 1)->get());
        } catch (\PDOException $e) {
            // the migration 2026_11_15_000003_category_carousel is not run yet: the home page must still open
            error_log('CategoryCarouselService: ' . $e->getMessage());

            return [];
        }

        foreach ($found as $category) {
            $marked[(int) $category->id] = $category;
        }

        if ($marked === []) {
            return [];
        }

        $inStock = $this->inStock();
        $rows = [];
        $order = 0;

        // the catalog order: the tree walked as the catalog shows it (name order)
        foreach ($this->catalogOrder() as $id) {
            if (!isset($marked[$id])) {
                continue;
            }

            $category = $marked[$id];
            $image = $this->picture($category);

            if ($image === null || !$this->hasStock($id, $inStock)) {
                continue;
            }

            $rows[] = [
                'popularity' => (int) $category->carousel_popularity,
                'order' => $order++,
                'card' => ['name' => (string) $category->name, 'url' => $this->catalog->url($category), 'image' => $image],
            ];
        }

        usort($rows, static fn (array $a, array $b): int => [$b['popularity'], $a['order']] <=> [$a['popularity'], $b['order']]);

        return array_map(static fn (array $row): array => $row['card'], array_slice($rows, 0, max(1, min($limit, 40))));
    }

    private function picture(Category $category): ?string
    {
        foreach ([$category->carousel_icon, $category->image] as $path) {
            if (is_string($path) && $path !== '' && ImageUploader::isValidPath($path)) {
                return $path;
            }
        }

        return null;
    }

    /** @return int[] category ids in the catalog order (parents before children, siblings by name) */
    private function catalogOrder(): array
    {
        $ids = [];
        $walk = function (Category $category) use (&$walk, &$ids): void {
            $id = (int) $category->id;

            if (isset($ids[$id])) {
                return;
            }

            $ids[$id] = true;

            foreach ($this->catalog->children($id) as $child) {
                $walk($child);
            }
        };

        foreach ($this->catalog->roots() as $root) {
            $walk($root);
        }

        return array_keys($ids);
    }

    /** @return array<int,int> category id => number of products in stock that belong to it directly */
    private function inStock(): array
    {
        $products = Connection::getQuotedTableName('products');
        $rows = Connection::getInstance()
            ->query("SELECT category_id, COUNT(*) FROM {$products} WHERE category_id IS NOT NULL AND stock > 0 GROUP BY category_id")
            ->fetchAll(\PDO::FETCH_KEY_PAIR);

        return array_map('intval', $rows);
    }

    private function hasStock(int $id, array $inStock): bool
    {
        foreach ($this->catalog->descendantIds($id) as $inner) {
            if (($inStock[$inner] ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }
}
