<?php

namespace App\Seo\Sitemap;

use App\Http\LocaleUrl;
use App\Models\Category;
use App\Models\ContentPage;
use App\Models\Product;
use App\Services\CategoryCatalog;
use CoreCommerce\Core\Database\Connection;

/**
 * Builds the static XML maps: one index (sitemap.xml) that links only to the maps of the types
 * (sitemap-pages.xml, sitemap-categories.xml, sitemap-products.xml). A type with more than LIMIT addresses
 * is split into sitemap-products-1.xml, sitemap-products-2.xml, ...
 *
 * Only canonical addresses that answer 200 and are open for indexing are written: no redirects, no pagination,
 * no filters / UTM, no cart, account, search or admin pages. Files are written to a temporary name and renamed,
 * so a crawler never reads a half-written map; maps of an earlier run that are no longer needed are removed.
 *
 * The generator knows nothing about HTTP: it needs the site URL (https://example.com, no trailing slash) and a directory.
 */
final class SitemapGenerator
{
    public const LIMIT = 50000;
    public const INDEX_FILE = 'sitemap.xml';
    public const TYPES = ['pages', 'categories', 'products'];
    private const BATCH = 2000;
    private const NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';

    public function __construct(private string $directory, private int $limit = self::LIMIT, private ?LocaleUrl $urls = null)
    {
        if ($this->limit < 1 || $this->limit > self::LIMIT) {
            throw new \InvalidArgumentException('Sitemap limit must be between 1 and ' . self::LIMIT . '.');
        }
    }

    /**
     * @return array{time: string, urls: int, files: array<int,array{file: string, urls: int, type: string}>}
     */
    public function generate(string $siteUrl): array
    {
        if (!is_dir($this->directory) || !is_writable($this->directory)) {
            throw new \RuntimeException('sitemap_error_not_writable');
        }

        $siteUrl = rtrim($siteUrl, '/');
        $written = [];
        $files = [];
        $total = 0;

        try {
            foreach (self::TYPES as $type) {
                $writer = new SitemapPartWriter($this->directory, 'sitemap-' . $type, $this->limit);

                foreach ($this->entries($type, $siteUrl) as $entry) {
                    foreach ($this->variants($entry['loc'], $siteUrl) as $loc => $alternates) {
                        $writer->add($loc, $entry['lastmod'], $alternates);
                    }
                }

                foreach ($writer->finish() as $part) {
                    $written[] = $part['file'];
                    $files[] = $part + ['type' => $type];
                    $total += $part['urls'];
                }
            }

            $this->writeIndex($siteUrl, $files);
            $written[] = self::INDEX_FILE;
        } catch (\Throwable $e) {
            foreach (glob($this->directory . '/sitemap*.tmp') ?: [] as $tmp) {
                @unlink($tmp);
            }

            throw $e;
        }

        $this->removeStale($written);

        return ['time' => gmdate('c'), 'urls' => $total, 'files' => $files];
    }

    /**
     * The address of a page in every language, each listing all of them.
     *
     * @return array<string,array<string,string>> address => hreflang => address
     */
    private function variants(string $loc, string $siteUrl): array
    {
        if ($this->urls === null || $this->urls->languages() === []) {
            return [$loc => []];
        }

        $path = substr($loc, strlen($siteUrl));
        $alternates = [];

        foreach ([$this->urls->main(), ...$this->urls->languages()] as $code) {
            $alternates[$code] = $siteUrl . $this->urls->add($path, $code);
        }

        $alternates['x-default'] = $loc;

        return array_fill_keys(array_values($alternates), $alternates);
    }

    /** @return \Generator<int,array{loc: string, lastmod: ?string}> */
    private function entries(string $type, string $siteUrl): \Generator
    {
        return match ($type) {
            'pages' => $this->pages($siteUrl),
            'categories' => $this->categories($siteUrl),
            default => $this->products($siteUrl),
        };
    }

    /** The home page and the published content pages. */
    private function pages(string $siteUrl): \Generator
    {
        yield ['loc' => $siteUrl . '/', 'lastmod' => null];

        $table = ContentPage::getTable();
        $stmt = Connection::getInstance()->query("SELECT slug, updated_at FROM {$table} WHERE is_published = 1 ORDER BY sort_order, id");

        while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            yield ['loc' => $siteUrl . '/pages/' . rawurlencode((string) $row['slug']), 'lastmod' => $this->date($row['updated_at'])];
        }
    }

    /** Categories that have at least one product in themselves or in a subcategory (an empty page is not worth indexing). */
    private function categories(string $siteUrl): \Generator
    {
        $pdo = Connection::getInstance();
        $categories = Category::getTable();
        $products = Product::getTable();
        $rows = $pdo->query("SELECT id, slug, parent_id, updated_at FROM {$categories} ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);
        $counts = $pdo->query("SELECT category_id, COUNT(*) AS n FROM {$products} WHERE category_id IS NOT NULL GROUP BY category_id")->fetchAll(\PDO::FETCH_KEY_PAIR);

        $byId = [];

        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;
        }

        // a product counts for its category and for every ancestor
        $filled = [];

        foreach ($counts as $categoryId => $n) {
            $id = (int) $categoryId;

            for ($step = 0; $id > 0 && isset($byId[$id]) && $step < 20; $step++) {
                $filled[$id] = true;
                $id = (int) ($byId[$id]['parent_id'] ?? 0);
            }
        }

        foreach ($byId as $id => $row) {
            if (!isset($filled[$id])) {
                continue;
            }

            $chain = $this->chain($byId, $id);

            if ($chain === null) {
                continue; // a broken chain (cycle / missing parent) has no canonical address
            }

            yield [
                'loc' => $siteUrl . CategoryCatalog::BASE_URL . '/' . implode('/', array_map(fn (string $s) => rawurlencode($s), $chain)),
                'lastmod' => $this->date($row['updated_at']),
            ];
        }
    }

    /**
     * @param array<int,array<string,mixed>> $byId
     * @return string[]|null slugs from the root down to the category
     */
    private function chain(array $byId, int $id): ?array
    {
        $slugs = [];

        for ($step = 0; $step < 20; $step++) {
            $slugs[] = (string) $byId[$id]['slug'];
            $parent = $byId[$id]['parent_id'] ?? null;

            if ($parent === null) {
                return array_reverse($slugs);
            }

            if (!isset($byId[(int) $parent])) {
                return null;
            }

            $id = (int) $parent;
        }

        return null;
    }

    /** Products are read in batches by id, so a big catalog never sits in memory. */
    private function products(string $siteUrl): \Generator
    {
        $pdo = Connection::getInstance();
        $table = Product::getTable();
        $stmt = $pdo->prepare("SELECT id, slug, updated_at FROM {$table} WHERE id > ? ORDER BY id LIMIT " . self::BATCH);
        $last = 0;

        do {
            $stmt->execute([$last]);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            foreach ($rows as $row) {
                $last = (int) $row['id'];

                yield ['loc' => $siteUrl . '/products/' . rawurlencode((string) $row['slug']), 'lastmod' => $this->date($row['updated_at'])];
            }
        } while (count($rows) === self::BATCH);
    }

    private function date(mixed $value): ?string
    {
        if (!is_string($value) || $value === '' || str_starts_with($value, '0000')) {
            return null;
        }

        try {
            return (new \DateTimeImmutable($value))->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array<int,array{file: string, urls: int, type: string}> $files */
    private function writeIndex(string $siteUrl, array $files): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<sitemapindex xmlns="' . self::NS . '">' . "\n";

        foreach ($files as $file) {
            $xml .= '  <sitemap><loc>' . self::e($siteUrl . '/' . $file['file']) . '</loc><lastmod>' . gmdate('Y-m-d') . '</lastmod></sitemap>' . "\n";
        }

        SitemapPartWriter::atomicWrite($this->directory . '/' . self::INDEX_FILE, $xml . '</sitemapindex>' . "\n");
    }

    /** @param string[] $keep */
    private function removeStale(array $keep): void
    {
        foreach (glob($this->directory . '/sitemap*.xml') ?: [] as $path) {
            if (preg_match('/^sitemap(-(pages|categories|products)(-\d+)?)?\.xml$/', basename($path)) && !in_array(basename($path), $keep, true)) {
                @unlink($path);
            }
        }
    }

    public static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
