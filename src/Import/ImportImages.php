<?php

declare(strict_types=1);

namespace App\Import;

use App\Models\Product;
use App\Services\MediaSettingsService;
use App\Services\ProductImageService;
use CoreCommerce\Core\Database\Connection;

/**
 * The photos of a CSV import (column "images": https addresses or names of files from the folder storage/import_images, separated by "|" or a line break).
 *
 * A photo is NOT handled inside the rows of the import: it is downloaded, checked and written as three WebP copies, and a catalogue
 * of thousands of rows would not finish in a web request. While the rows are imported, every address only becomes a row of the
 * table product_import_images (saved in the same transaction as the product). When the rows are finished, the import goes on in
 * a second stage: one photo at a time until the time of the step is used up (work()), so the page keeps asking for the next step.
 *
 * Rules: at most ProductImageService::MAX_PER_PRODUCT photos per product (the first photo of a product without photos is its main
 * photo); an address that was already imported for this product, and the photo is still there, is skipped, so the same file can be
 * imported again; a photo that cannot be loaded never stops the import, it is reported as a warning of its row; a failed download
 * is tried MAX_ATTEMPTS times (after the other photos), the other problems (not an image, too large) at once.
 */
class ImportImages
{
    public const MAX_ATTEMPTS = 3;
    private const RETRY = ['import_image_download_failed'];
    /** Parameters that the texts of the errors of the photo processor need. */
    private const PARAMS = ['error_image_size' => ['size' => 5], 'error_product_images_limit' => ['max' => ProductImageService::MAX_PER_PRODUCT]];

    private ?ImportImageDownloader $downloader = null;
    private ?ProductImageService $service = null;

    public function __construct(private MediaSettingsService $media)
    {
    }

    /** Replaces the network (tests). */
    public function useDownloader(ImportImageDownloader $downloader): void
    {
        $this->downloader = $downloader;
    }

    /** @return list<string> the addresses in the cell: separated by "|" or a line break, empty parts dropped */
    public static function split(string $cell): array
    {
        $parts = preg_split('/[|\n]+/', $cell) ?: [];

        return array_values(array_filter(array_map('trim', $parts), static fn (string $p): bool => $p !== ''));
    }

    /** The folder where the person puts photo files (by FTP or a file manager); the CSV then holds only their names. */
    public static function folder(): string
    {
        return STORAGE_PATH . DIRECTORY_SEPARATOR . 'import_images';
    }

    /** A cell part that is not an address is the name of a file in the folder: a file name, or a path with folders inside it. */
    public static function isLocal(string $source): bool
    {
        return !str_contains($source, '://');
    }

    /**
     * The file of a name from the CSV, or null when the name is not acceptable (a path out of the folder, other file types) or there is no such file.
     * @return array{path: ?string, error: ?string}
     */
    public static function localFile(string $name): array
    {
        $name = str_replace('\\', '/', $name);

        if ($name === '' || strlen($name) > 200 || str_starts_with($name, '/') || preg_match('#(^|/)\.\.?(/|$)#', $name) || preg_match('/[\x00-\x1f<>:"|?*]/', $name) || !preg_match('/\.(jpe?g|png|webp)$/i', $name)) {
            return ['path' => null, 'error' => 'import_image_file_invalid'];
        }

        $root = realpath(self::folder());
        $file = $root !== false ? realpath($root . DIRECTORY_SEPARATOR . $name) : false;

        if ($file === false || !is_file($file) || !str_starts_with($file, $root . DIRECTORY_SEPARATOR)) {
            return ['path' => null, 'error' => 'import_image_file_missing'];
        }

        return ['path' => $file, 'error' => null];
    }

    /**
     * Drops the addresses of photos that this product already has (an exported file names them by their address in the shop).
     *
     * @param list<string> $sources
     * @return list<string>
     */
    public function withoutOwn(int $productId, array $sources): array
    {
        $table = Connection::getQuotedTableName('product_images');
        $stmt = Connection::getInstance()->prepare("SELECT filename FROM {$table} WHERE product_id = ?");
        $stmt->execute([$productId]);
        $own = array_flip($stmt->fetchAll(\PDO::FETCH_COLUMN));

        return array_values(array_filter($sources, static fn (string $source): bool => !(
            preg_match('#/uploads/products/(?:original|medium|thumb)/([a-f0-9]{32})\.webp$#', $source, $m) && isset($own[$m[1]])
        )));
    }

    /**
     * Which addresses of a cell will be used.
     *
     * @param list<string> $sources
     * @return array{valid: list<string>, warnings: list<array{column: string, code: string, params: array<string,scalar>}>}
     */
    public function check(array $sources): array
    {
        $valid = [];
        $warnings = [];

        foreach ($sources as $url) {
            $problem = self::isLocal($url) ? self::localFile($url)['error'] : ImportImageDownloader::checkUrl($url);

            if ($problem !== null) {
                $warnings[] = ['column' => 'images', 'code' => $problem, 'params' => ['url' => mb_substr($url, 0, 60), 'name' => mb_substr($url, 0, 60)]];

                continue;
            }

            if (!in_array($url, $valid, true)) {
                $valid[] = $url;
            }
        }

        if (count($valid) > ProductImageService::MAX_PER_PRODUCT) {
            $valid = array_slice($valid, 0, ProductImageService::MAX_PER_PRODUCT);
            $warnings[] = ['column' => 'images', 'code' => 'import_image_over_limit', 'params' => ['max' => ProductImageService::MAX_PER_PRODUCT]];
        }

        return ['valid' => $valid, 'warnings' => $warnings];
    }

    /**
     * Puts the addresses into the queue of the import (inside the transaction of the row).
     *
     * @param list<string> $urls already checked by check()
     * @return int how many photos were queued
     */
    public function schedule(int $importId, int $productId, string $sku, int $line, array $urls): int
    {
        $table = Connection::getQuotedTableName('product_import_images');
        $insert = Connection::getInstance()->prepare("INSERT INTO {$table} (import_id, product_id, sku, line_number, url, url_hash) VALUES (?, ?, ?, ?, ?, ?)");

        foreach ($urls as $url) {
            $insert->execute([$importId, $productId, mb_substr($sku, 0, 64), $line, $url, sha1($url)]);
        }

        return count($urls);
    }

    /** @return array{total: int, pending: int, done: int, skipped: int, failed: int} */
    public function counts(int $importId): array
    {
        $table = Connection::getQuotedTableName('product_import_images');
        $stmt = Connection::getInstance()->prepare("SELECT status, COUNT(*) FROM {$table} WHERE import_id = ? GROUP BY status");
        $stmt->execute([$importId]);
        $counts = ['total' => 0, 'pending' => 0, 'done' => 0, 'skipped' => 0, 'failed' => 0];

        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$status, $count]) {
            if (isset($counts[$status])) {
                $counts[$status] = (int) $count;
            }

            $counts['total'] += (int) $count;
        }

        return $counts;
    }

    public function pending(int $importId): int
    {
        return $this->counts($importId)['pending'];
    }

    /**
     * Handles the waiting photos one by one until the deadline.
     *
     * @return list<array{line: int, sku: string, code: string, params: array<string,scalar>}> the photos that failed for good in this call
     */
    public function work(int $importId, float $deadline): array
    {
        $failures = [];
        $table = Connection::getQuotedTableName('product_import_images');
        $pdo = Connection::getInstance();

        do {
            $next = $pdo->prepare("SELECT * FROM {$table} WHERE import_id = ? AND status = 'pending' ORDER BY attempts, id LIMIT 1");
            $next->execute([$importId]);
            $job = $next->fetch(\PDO::FETCH_ASSOC);

            if ($job === false) {
                break;
            }

            $attempts = (int) $job['attempts'] + 1;
            // counted before the work: a photo that kills the process (time, memory) must not be tried for ever
            $pdo->prepare("UPDATE {$table} SET attempts = ? WHERE id = ?")->execute([$attempts, $job['id']]);
            $outcome = $attempts > self::MAX_ATTEMPTS ? ['status' => 'failed', 'error' => 'error_image_upload', 'image_id' => null] : $this->handle($job);

            if ($outcome['status'] === 'retry') {
                $outcome = $attempts >= self::MAX_ATTEMPTS ? ['status' => 'failed', 'error' => $outcome['error'], 'image_id' => null] : $outcome;
            }

            if ($outcome['status'] === 'retry') {
                $pdo->prepare("UPDATE {$table} SET attempts = ?, error = ? WHERE id = ?")->execute([$attempts, $outcome['error'], $job['id']]);

                continue;
            }

            $pdo->prepare("UPDATE {$table} SET status = ?, attempts = ?, error = ?, image_id = ? WHERE id = ?")
                ->execute([$outcome['status'], $attempts, $outcome['error'], $outcome['image_id'], $job['id']]);

            if ($outcome['status'] === 'failed') {
                $failures[] = [
                    'line' => (int) $job['line_number'], 'sku' => (string) $job['sku'], 'code' => (string) $outcome['error'],
                    'params' => (self::PARAMS[$outcome['error']] ?? []) + ['url' => mb_substr((string) $job['url'], 0, 60)],
                ];
            }
        } while (microtime(true) < $deadline);

        return $failures;
    }

    /**
     * @param array<string,mixed> $job
     * @return array{status: string, error: ?string, image_id: ?int} status: done | skipped | failed | retry
     */
    private function handle(array $job): array
    {
        $productId = (int) $job['product_id'];

        if (Product::find($productId) === null) {
            return ['status' => 'failed', 'error' => 'error_product_not_found', 'image_id' => null];
        }

        if ($this->known($productId, (string) $job['url_hash'])) {
            return ['status' => 'skipped', 'error' => null, 'image_id' => null];
        }

        if (self::isLocal((string) $job['url'])) {
            $local = self::localFile((string) $job['url']);
            $copy = $local['path'] !== null ? tempnam(sys_get_temp_dir(), 'ccimg') : false;

            // the file of the folder is copied: it is never touched, the copy is deleted after the photo is processed
            $downloaded = $copy !== false && @copy((string) $local['path'], $copy)
                ? ['path' => $copy, 'error' => null]
                : ['path' => null, 'error' => $local['error'] ?? 'import_image_file_missing'];
        } else {
            $downloaded = ($this->downloader ??= new ImportImageDownloader())->download((string) $job['url']);
        }

        if ($downloaded['error'] !== null || $downloaded['path'] === null) {
            $error = (string) ($downloaded['error'] ?? 'import_image_download_failed');

            return ['status' => in_array($error, self::RETRY, true) ? 'retry' : 'failed', 'error' => $error, 'image_id' => null];
        }

        $path = $downloaded['path'];

        try {
            $file = ['name' => basename((string) parse_url((string) $job['url'], PHP_URL_PATH)), 'type' => '', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => (int) @filesize($path)];
            $result = $this->images()->add($productId, [$file]);
        } catch (\Throwable $e) {
            error_log('Product import photo ' . $job['url'] . ': ' . $e->getMessage());

            return ['status' => 'failed', 'error' => 'error_image_upload', 'image_id' => null];
        } finally {
            @unlink($path);
        }

        if ($result['errors'] !== []) {
            return ['status' => 'failed', 'error' => (string) $result['errors'][0]['error'], 'image_id' => null];
        }

        return ['status' => 'done', 'error' => null, 'image_id' => (int) ($result['ids'][0] ?? 0) ?: null];
    }

    /** True when this address was imported for the product before and that photo is still in the product. */
    private function known(int $productId, string $hash): bool
    {
        $jobs = Connection::getQuotedTableName('product_import_images');
        $images = Connection::getQuotedTableName('product_images');
        $stmt = Connection::getInstance()->prepare("SELECT 1 FROM {$jobs} j JOIN {$images} i ON i.id = j.image_id WHERE j.product_id = ? AND j.url_hash = ? AND j.status = 'done' LIMIT 1");
        $stmt->execute([$productId, $hash]);

        return $stmt->fetchColumn() !== false;
    }

    private function images(): ProductImageService
    {
        return $this->service ??= new ProductImageService(new ImportPhotoProcessor($this->media, PUBLIC_PATH . DIRECTORY_SEPARATOR . 'uploads'));
    }
}
