<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductImage;
use CoreCommerce\Core\TransactionManager;

/**
 * The photos of a product: at most MAX_PER_PRODUCT, exactly one of them is the main photo.
 * Errors are translation keys.
 */
class ProductImageService
{
    public const MAX_PER_PRODUCT = 5;

    public function __construct(private ProductImageProcessor $processor)
    {
    }

    /**
     * @return ProductImage[] main photo first, then by order
     */
    public function list(int $productId): array
    {
        $images = ProductImage::where('product_id', '=', $productId)->orderBy('sort_order')->orderBy('id')->get();
        usort($images, fn ($a, $b) => ((int) $b->is_main <=> (int) $a->is_main));

        return $images;
    }

    /**
     * File name of the main photo of each product (one query), for the product lists.
     *
     * @param int[] $productIds
     * @return array<int,string> product id => name (32 hex characters)
     */
    public function mainImages(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $names = [];

        foreach (ProductImage::whereIn('product_id', array_map('intval', $productIds))->where('is_main', '=', 1)->get() as $image) {
            $names[(int) $image->product_id] = (string) $image->filename;
        }

        return $names;
    }

    /**
     * Normalises the multiple-file shape of $_FILES (name[], tmp_name[], ...) into a list of single entries.
     * Entries where nothing was chosen are dropped.
     *
     * @return array<int, array<string,mixed>>
     */
    public static function normalizeFiles(mixed $files): array
    {
        if (!is_array($files) || !isset($files['name'])) {
            return [];
        }

        if (!is_array($files['name'])) {
            return ImageUploader::hasUpload($files) ? [$files] : [];
        }

        $list = [];

        foreach (array_keys($files['name']) as $i) {
            $entry = [];

            foreach (['name', 'type', 'tmp_name', 'error', 'size'] as $key) {
                $entry[$key] = $files[$key][$i] ?? null;
            }

            if (ImageUploader::hasUpload($entry)) {
                $list[] = $entry;
            }
        }

        return $list;
    }

    /**
     * Adds the photos to the product. Valid files are saved, the others are reported.
     *
     * @param array<int, array<string,mixed>> $files entries of $_FILES (see normalizeFiles)
     * @return array{added: int, errors: array<int, array{name: string, error: string}>, ids: array<int,int>}
     *         ids: position of the file in $files => id of the created photo (only for saved files)
     */
    public function add(int $productId, array $files): array
    {
        $errors = [];
        $added = 0;
        $ids = [];

        if (Product::find($productId) === null) {
            return ['added' => 0, 'errors' => [['name' => '', 'error' => 'error_product_not_found']], 'ids' => []];
        }

        $count = ProductImage::where('product_id', '=', $productId)->count();

        foreach (array_values($files) as $position => $file) {
            $label = is_string($file['name'] ?? null) ? mb_substr(basename(str_replace('\\', '/', $file['name'])), 0, 100) : '';

            if ($count >= self::MAX_PER_PRODUCT) {
                $errors[] = ['name' => $label, 'error' => 'error_product_images_limit'];
                continue;
            }

            $result = $this->processor->process($file);

            if ($result['error'] !== null) {
                $errors[] = ['name' => $label, 'error' => $result['error']];
                continue;
            }

            $name = (string) $result['name'];

            try {
                $created = TransactionManager::transaction(function () use ($productId, $name, $count) {
                    $max = 0;

                    foreach (ProductImage::where('product_id', '=', $productId)->get() as $existing) {
                        $max = max($max, (int) $existing->sort_order);
                    }

                    return ProductImage::create([
                        'product_id' => $productId,
                        'filename' => $name,
                        'sort_order' => $max + 1,
                        'is_main' => $count === 0 ? 1 : 0,
                    ]);
                });
            } catch (\RuntimeException) {
                $this->processor->delete($name);
                $errors[] = ['name' => $label, 'error' => 'error_image_upload'];
                continue;
            }

            $ids[$position] = (int) $created->id;
            $count++;
            $added++;
        }

        return ['added' => $added, 'errors' => $errors, 'ids' => $ids];
    }

    /** Deletes the three files of a photo (the database rows are removed with the product). */
    public function deleteFiles(string $name): void
    {
        $this->processor->delete($name);
    }

    /** Deletes a photo (the three files too). When it was the main one, the next photo becomes the main one. */
    public function delete(int $productId, int $imageId): bool
    {
        $image = $this->findOf($productId, $imageId);

        if ($image === null) {
            return false;
        }

        $name = (string) $image->filename;
        $wasMain = (int) $image->is_main === 1;

        TransactionManager::transaction(function () use ($image, $productId, $wasMain) {
            $image->delete();

            if ($wasMain) {
                $next = ProductImage::where('product_id', '=', $productId)->orderBy('sort_order')->orderBy('id')->first();

                if ($next !== null) {
                    $next->is_main = 1;
                    $next->save();
                }
            }
        });

        $this->processor->delete($name);

        return true;
    }

    public function setMain(int $productId, int $imageId): bool
    {
        $image = $this->findOf($productId, $imageId);

        if ($image === null) {
            return false;
        }

        TransactionManager::transaction(function () use ($image, $productId) {
            ProductImage::where('product_id', '=', $productId)->update(['is_main' => 0]);
            $image->is_main = 1;
            $image->save();
        });

        return true;
    }

    private function findOf(int $productId, int $imageId): ?ProductImage
    {
        $image = ProductImage::find($imageId);

        return $image !== null && (int) $image->product_id === $productId ? $image : null;
    }
}
