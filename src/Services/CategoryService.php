<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Category;
use App\Support\Slugger;
use App\Translation\TranslationForm;
use App\Translation\TranslationSchema;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\TransactionManager;

/**
 * Business logic of the category admin: validation, saving (with the image), tree and safe deletion.
 * Errors are translation keys indexed by field ('_form' for general ones).
 */
class CategoryService
{
    public const NAME_MIN = 2;
    public const NAME_MAX = 150;
    public const SLUG_MAX = 150;
    public const DESCRIPTION_MAX = 5000;
    public const META_TITLE_MAX = 255;
    public const META_DESCRIPTION_MAX = 500;

    public const POPULARITY_MAX = 9999;

    private const IMAGE_DIRECTORY = 'categories';
    private const ICON_DIRECTORY = 'category-icons';

    public function __construct(private ImageUploader $images, private TranslationForm $translations)
    {
    }

    /**
     * @return array<int, array{category: Category, depth: int, children: int, products: int}> in tree order
     */
    public function tree(): array
    {
        $all = Category::all();
        $byParent = [];

        foreach ($all as $category) {
            $byParent[(int) $category->parent_id][] = $category;
        }

        foreach ($byParent as &$siblings) {
            usort($siblings, fn ($a, $b) => strnatcasecmp((string) $a->name, (string) $b->name));
        }

        unset($siblings);

        $known = [];

        foreach ($all as $category) {
            $known[(int) $category->id] = true;
        }

        $products = $this->productCounts();
        $rows = [];
        $visited = [];

        $walk = function (int $parentId, int $depth) use (&$walk, &$rows, &$visited, $byParent, $products): void {
            foreach ($byParent[$parentId] ?? [] as $category) {
                $id = (int) $category->id;

                if (isset($visited[$id])) {
                    continue;
                }

                $visited[$id] = true;
                $rows[] = [
                    'category' => $category,
                    'depth' => $depth,
                    'children' => count($byParent[$id] ?? []),
                    'products' => $products[$id] ?? 0,
                ];
                $walk($id, $depth + 1);
            }
        };

        $walk(0, 0);

        // Categories whose parent does not exist (broken data) are still shown, at the top level.
        foreach ($all as $category) {
            if (!isset($visited[(int) $category->id]) && !isset($known[(int) $category->parent_id])) {
                $visited[(int) $category->id] = true;
                $rows[] = ['category' => $category, 'depth' => 0, 'children' => count($byParent[(int) $category->id] ?? []), 'products' => $products[(int) $category->id] ?? 0];
                $walk((int) $category->id, 1);
            }
        }

        return $rows;
    }

    /**
     * Options for the "parent category" select: the tree without the category itself and its descendants.
     *
     * @return array<int, array{id: int, name: string, depth: int}>
     */
    public function parentOptions(?int $excludeId = null): array
    {
        $excluded = $excludeId !== null ? $this->descendantIds($excludeId) : [];
        $options = [];

        foreach ($this->tree() as $row) {
            $id = (int) $row['category']->id;

            if (isset($excluded[$id])) {
                continue;
            }

            $options[] = ['id' => $id, 'name' => (string) $row['category']->name, 'depth' => $row['depth']];
        }

        return $options;
    }

    /**
     * Id of the category and all its descendants (cycle-safe), as keys.
     *
     * @return array<int, true>
     */
    public function descendantIds(int $rootId): array
    {
        $childrenOf = [];

        foreach (Category::all() as $category) {
            if ($category->parent_id !== null) {
                $childrenOf[(int) $category->parent_id][] = (int) $category->id;
            }
        }

        $ids = [$rootId => true];
        $queue = [$rootId];

        while ($queue !== []) {
            foreach ($childrenOf[array_shift($queue)] ?? [] as $childId) {
                if (!isset($ids[$childId])) {
                    $ids[$childId] = true;
                    $queue[] = $childId;
                }
            }
        }

        return $ids;
    }

    /**
     * Validates the form and saves the category.
     *
     * @param array $input raw $_POST
     * @param mixed $file  $_FILES['image'] (or null)
     * @param mixed $iconFile $_FILES['carousel_icon'] (or null): the icon of the home page category carousel
     * @return array{category: ?Category, errors: array<string,string>, values: array<string,mixed>}
     */
    public function save(array $input, mixed $file, ?Category $existing = null, mixed $iconFile = null): array
    {
        $errors = [];
        $values = $this->normalize($input);
        $ignoreId = $existing !== null ? (int) $existing->id : null;

        $this->validateName($values['name'], $errors);
        $this->validateSlug($values, $ignoreId, $errors);
        $this->validateParent($values['parent_id'], $values['parent_raw'], $ignoreId, $errors);
        $this->validateLength($values['description'], self::DESCRIPTION_MAX, 'description', 'error_description_long', $errors);
        $this->validateLength($values['meta_title'], self::META_TITLE_MAX, 'meta_title', 'error_meta_title_long', $errors);
        $this->validateLength($values['meta_description'], self::META_DESCRIPTION_MAX, 'meta_description', 'error_meta_description_long', $errors);

        $this->validatePopularity($values, $errors);

        $translated = $this->translations->clean(TranslationSchema::CATEGORY, $input['translations'] ?? null);
        $values['translations'] = $translated['rows'];

        if ($translated['errors'] !== []) {
            $errors['translations'] = $translated['errors'];
        }

        $upload = ['path' => null, 'error' => null];
        $iconUpload = ['path' => null, 'error' => null];

        if (ImageUploader::hasUpload($file)) {
            $upload = $this->images->store($file, self::IMAGE_DIRECTORY);

            if ($upload['error'] !== null) {
                $errors['image'] = $upload['error'];
            }
        }

        if (ImageUploader::hasUpload($iconFile)) {
            $iconUpload = $this->images->store($iconFile, self::ICON_DIRECTORY);

            if ($iconUpload['error'] !== null) {
                $errors['carousel_icon'] = $iconUpload['error'];
            }
        }

        // a category in the carousel needs a picture: its own icon, or else the category image
        $oldIcon = $existing !== null && $existing->carousel_icon !== null ? (string) $existing->carousel_icon : null;
        $hasImage = $upload['path'] !== null || ($existing !== null && $existing->image !== null && !$values['remove_image']);
        $hasIcon = $iconUpload['path'] !== null || ($oldIcon !== null && !$values['remove_carousel_icon']);

        if ($values['show_in_carousel'] && !$hasIcon && !$hasImage && !isset($errors['carousel_icon'])) {
            $errors['carousel_icon'] = 'error_carousel_icon_required';
        }

        if ($errors !== []) {
            $this->images->delete($upload['path']);
            $this->images->delete($iconUpload['path']);

            return ['category' => null, 'errors' => $errors, 'values' => $values];
        }

        $newIcon = $oldIcon;

        if ($iconUpload['path'] !== null) {
            $newIcon = $iconUpload['path'];
        } elseif ($values['remove_carousel_icon']) {
            $newIcon = null;
        }

        $oldImage = $existing !== null ? ($existing->image !== null ? (string) $existing->image : null) : null;
        $newImage = $oldImage;

        if ($upload['path'] !== null) {
            $newImage = $upload['path'];
        } elseif ($values['remove_image']) {
            $newImage = null;
        }

        try {
            $category = TransactionManager::transaction(function () use ($existing, $values, $newImage, $newIcon, $translated) {
                $category = $existing ?? new Category();

                $category->name = $values['name'];
                $category->slug = $values['slug'];
                $category->parent_id = $values['parent_id'];
                $category->description = $values['description'];
                $category->image = $newImage;
                $category->meta_title = $values['meta_title'];
                $category->meta_description = $values['meta_description'];
                $category->carousel_icon = $newIcon;
                $category->show_in_carousel = $values['show_in_carousel'] ? 1 : 0;
                $category->carousel_popularity = $values['carousel_popularity'];
                $category->save();
                $this->translations->save(TranslationSchema::CATEGORY, (int) $category->id, $translated['rows']);

                return $category;
            });
        } catch (\RuntimeException $e) {
            $this->images->delete($upload['path']);
            $this->images->delete($iconUpload['path']);

            if ($this->isDuplicateEntry($e)) {
                return ['category' => null, 'errors' => ['slug' => 'error_slug_taken'], 'values' => $values];
            }

            throw $e;
        }

        if ($oldImage !== null && $oldImage !== $newImage) {
            $this->images->delete($oldImage);
        }

        if ($oldIcon !== null && $oldIcon !== $newIcon) {
            $this->images->delete($oldIcon);
        }

        return ['category' => $category, 'errors' => [], 'values' => $values];
    }

    /**
     * @return ?string translation key of the reason why the category cannot be deleted, null when it was deleted
     */
    public function delete(Category $category): ?string
    {
        $id = (int) $category->id;

        if (Category::where('parent_id', '=', $id)->count() > 0) {
            return 'error_category_has_children';
        }

        // Only the main category holds a category back: an additional link simply goes away with it.
        if ($this->mainProductCount($id) > 0) {
            return 'error_category_has_products';
        }

        $image = $category->image !== null ? (string) $category->image : null;
        $icon = $category->carousel_icon !== null ? (string) $category->carousel_icon : null;

        try {
            $category->delete();
        } catch (\RuntimeException) {
            // The database refused (a row was added in the meantime): nothing has been removed.
            return 'error_category_in_use';
        }

        $this->images->delete($image);
        $this->images->delete($icon);

        return null;
    }

    private function mainProductCount(int $categoryId): int
    {
        $products = Connection::getQuotedTableName('products');
        $stmt = Connection::getInstance()->prepare("SELECT COUNT(*) FROM {$products} WHERE category_id = ?");
        $stmt->execute([$categoryId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array<int,int> category id => number of products, additional categories included
     */
    public function productCounts(): array
    {
        return \App\Catalog\ProductCategories::counts();
    }

    /**
     * Cleans the raw input: only known fields, only strings, trimmed, line endings and control characters normalised.
     *
     * @return array{name: string, slug: string, parent_id: ?int, parent_raw: string, description: ?string, meta_title: ?string, meta_description: ?string, remove_image: bool, show_in_carousel: bool, carousel_popularity: int, popularity_raw: string, remove_carousel_icon: bool}
     */
    private function normalize(array $input): array
    {
        $text = fn (string $key): string => is_string($input[$key] ?? null) ? $input[$key] : '';

        $singleLine = function (string $value): string {
            $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

            return trim($value);
        };

        $multiLine = function (string $value): string {
            $value = str_replace(["\r\n", "\r"], "\n", $value);
            $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? $value;
            $value = preg_replace("/\n{3,}/", "\n\n", $value) ?? $value;

            return trim($value);
        };

        $valid = fn (string $value): string => mb_check_encoding($value, 'UTF-8') ? $value : '';

        $parentRaw = trim($text('parent_id'));
        $popularity = trim($text('carousel_popularity'));
        $description = $multiLine($valid($text('description')));
        $metaTitle = $singleLine($valid($text('meta_title')));
        $metaDescription = $singleLine($valid($text('meta_description')));

        return [
            'name' => $singleLine($valid($text('name'))),
            'slug' => mb_strtolower($singleLine($valid($text('slug'))), 'UTF-8'),
            'parent_id' => ctype_digit($parentRaw) && $parentRaw !== '' && strlen($parentRaw) <= 18 ? (int) $parentRaw : null,
            'parent_raw' => $parentRaw,
            'description' => $description !== '' ? $description : null,
            'meta_title' => $metaTitle !== '' ? $metaTitle : null,
            'meta_description' => $metaDescription !== '' ? $metaDescription : null,
            'remove_image' => ($input['remove_image'] ?? '') === '1',
            'show_in_carousel' => ($input['show_in_carousel'] ?? '') === '1',
            'popularity_raw' => $popularity,
            'carousel_popularity' => ctype_digit($popularity) && $popularity !== '' && strlen($popularity) <= 4 ? (int) $popularity : 0,
            'remove_carousel_icon' => ($input['remove_carousel_icon'] ?? '') === '1',
        ];
    }

    private function validatePopularity(array $values, array &$errors): void
    {
        $raw = $values['popularity_raw'];

        if ($raw !== '' && (!ctype_digit($raw) || strlen($raw) > 4 || (int) $raw > self::POPULARITY_MAX)) {
            $errors['carousel_popularity'] = 'error_carousel_popularity_invalid';
        }
    }

    private function validateName(string $name, array &$errors): void
    {
        if ($name === '') {
            $errors['name'] = 'error_category_name_required';
        } elseif (preg_match('/[\p{C}]/u', $name)) {
            $errors['name'] = 'error_category_name_invalid';
        } elseif (mb_strlen($name) < self::NAME_MIN) {
            $errors['name'] = 'error_category_name_short';
        } elseif (mb_strlen($name) > self::NAME_MAX) {
            $errors['name'] = 'error_category_name_long';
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
            $errors['slug'] = 'error_slug_taken';
        }
    }

    private function validateParent(?int $parentId, string $parentRaw, ?int $ignoreId, array &$errors): void
    {
        if ($parentRaw !== '' && $parentId === null) {
            $errors['parent_id'] = 'error_parent_invalid';

            return;
        }

        if ($parentId === null) {
            return;
        }

        if (Category::find($parentId) === null) {
            $errors['parent_id'] = 'error_parent_invalid';

            return;
        }

        if ($ignoreId !== null && isset($this->descendantIds($ignoreId)[$parentId])) {
            $errors['parent_id'] = 'error_parent_cycle';
        }
    }

    private function validateLength(?string $value, int $max, string $field, string $key, array &$errors): void
    {
        if ($value !== null && mb_strlen($value) > $max) {
            $errors[$field] = $key;
        }
    }

    private function uniqueSlug(string $base, ?int $ignoreId): string
    {
        $base = $base !== '' ? $base : 'category';
        $slug = $base;

        for ($i = 2; $this->slugExists($slug, $ignoreId); $i++) {
            $suffix = '-' . $i;
            $slug = substr($base, 0, self::SLUG_MAX - strlen($suffix)) . $suffix;
        }

        return $slug;
    }

    private function slugExists(string $slug, ?int $ignoreId): bool
    {
        // The column collation is case/accent-insensitive, so this also finds "Phones" for "phones".
        $query = Category::where('slug', '=', $slug);

        if ($ignoreId !== null) {
            $query->where('id', '<>', $ignoreId);
        }

        return $query->count() > 0;
    }

    private function isDuplicateEntry(\RuntimeException $e): bool
    {
        $previous = $e->getPrevious();

        return $previous instanceof \PDOException && (int) ($previous->errorInfo[1] ?? 0) === 1062;
    }
}
