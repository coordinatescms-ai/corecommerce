<?php

namespace App\Seo\Sitemap;

use App\Services\GeneralSettingsService;
use App\Services\SettingsService;
use App\Support\StoreInfo;

/**
 * Admin and cron face of the sitemap: generates the files, remembers the result of the last run,
 * keeps the "Sitemap:" lines of public/robots.txt in step with the real files and checks the files on disk.
 */
final class SitemapService
{
    public const SETTING = 'sitemap.report';
    private const MARK_BEGIN = '# BEGIN sitemap (managed automatically)';
    private const MARK_END = '# END sitemap';

    public function __construct(private SettingsService $settings, private StoreInfo $store, private string $publicPath, private ?\App\Http\LocaleUrl $urls = null)
    {
    }

    /**
     * Generates all maps. Throws \RuntimeException with a translation key (sitemap_error_*) when it cannot.
     *
     * @return array{time: string, urls: int, files: array<int,array{file: string, urls: int, type: string}>, robots: bool}
     */
    public function generate(?int $limit = null): array
    {
        $site = $this->store->getSiteUrl();

        if ($site === null) {
            throw new \RuntimeException('sitemap_error_no_site_url');
        }

        $report = (new SitemapGenerator($this->publicPath, $limit ?? SitemapGenerator::LIMIT, $this->urls))->generate($site);
        $report['robots'] = $this->updateRobots($site);
        $this->settings->setMany([self::SETTING => json_encode($report, JSON_UNESCAPED_SLASHES)]);

        return $report;
    }

    /** @return array{time: string, urls: int, files: array<int,array{file: string, urls: int, type: string}>, robots: bool}|null */
    public function lastReport(): ?array
    {
        $raw = $this->settings->get(self::SETTING);
        $data = $raw !== null ? json_decode($raw, true) : null;

        return is_array($data) && isset($data['files'], $data['time']) ? $data + ['urls' => 0, 'robots' => false] : null;
    }

    /** The index exists on disk (the "Check sitemap" button appears only then). */
    public function exists(): bool
    {
        return is_file($this->publicPath . '/' . SitemapGenerator::INDEX_FILE);
    }

    /**
     * Reads the files from disk and reports problems. Each problem is a translation key with parameters.
     *
     * @return array{ok: bool, files: int, urls: int, problems: array<int,array{key: string, params: array<string,string|int>}>, index_url: string}
     */
    public function check(): array
    {
        $problems = [];
        $files = 0;
        $urls = 0;
        $site = $this->store->getSiteUrl();
        $indexPath = $this->publicPath . '/' . SitemapGenerator::INDEX_FILE;
        $problem = static function (string $key, array $params = []) use (&$problems): void {
            $problems[] = ['key' => $key, 'params' => $params];
        };

        if ($site === null) {
            $problem('sitemap_check_no_site_url');
        } else {
            $host = (string) parse_url($site, PHP_URL_HOST);

            if (!str_starts_with($site, 'https://') && !in_array($host, ['localhost', '127.0.0.1'], true) && !str_ends_with($host, '.test') && !str_ends_with($host, '.local')) {
                $problem('sitemap_check_not_https', ['url' => $site]);
            }
        }

        $index = $this->load($indexPath);

        if ($index === null || $index->getName() !== 'sitemapindex') {
            $problem('sitemap_check_index_broken');
        } else {
            $seen = [];

            foreach ($index->sitemap as $entry) {
                $loc = trim((string) $entry->loc);
                $name = basename((string) parse_url($loc, PHP_URL_PATH));
                $files++;

                if ($site !== null && !str_starts_with($loc, $site . '/')) {
                    $problem('sitemap_check_foreign_host', ['file' => $name]);
                }

                if (isset($seen[$name])) {
                    $problem('sitemap_check_duplicate', ['file' => $name]);
                }

                $seen[$name] = true;
                $path = $this->publicPath . '/' . $name;

                if (!preg_match('/^sitemap-[a-z]+(-\d+)?\.xml$/', $name) || !is_file($path)) {
                    $problem('sitemap_check_missing_file', ['file' => $name]);
                    continue;
                }

                $map = $this->load($path);

                if ($map === null || $map->getName() !== 'urlset') {
                    $problem('sitemap_check_file_broken', ['file' => $name]);
                    continue;
                }

                $count = count($map->url);
                $urls += $count;

                if ($count > SitemapGenerator::LIMIT) {
                    $problem('sitemap_check_too_many', ['file' => $name, 'count' => $count]);
                }

                if (filesize($path) > 50 * 1024 * 1024) {
                    $problem('sitemap_check_too_big', ['file' => $name]);
                }

                foreach ($map->url as $url) {
                    $loc = (string) $url->loc;

                    if (str_contains($loc, '?') || str_contains($loc, '#')) {
                        $problem('sitemap_check_bad_url', ['file' => $name, 'url' => $loc]);
                        break;
                    }
                }
            }

            if ($files === 0) {
                $problem('sitemap_check_empty_index');
            }
        }

        if (!$this->robotsMentions($site)) {
            $problem('sitemap_check_robots');
        }

        return [
            'ok' => $problems === [],
            'files' => $files,
            'urls' => $urls,
            'problems' => $problems,
            'index_url' => ($site ?? '') . '/' . SitemapGenerator::INDEX_FILE,
        ];
    }

    private function load(string $path): ?\SimpleXMLElement
    {
        if (!is_file($path)) {
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_file($path, \SimpleXMLElement::class, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $xml === false ? null : $xml;
    }

    /** The private pages stay closed to crawlers under every language address too (lines of the "User-agent: *" group). */
    private function languageRules(): string
    {
        $rules = '';

        foreach ($this->urls?->languages() ?? [] as $code) {
            foreach (['cart', 'checkout', 'login', 'register', 'forgot-password', 'reset-password', 'profile', 'orders', 'wishlist', 'compare', 'search'] as $page) {
                $rules .= 'Disallow: /' . $code . '/' . $page . "\n";
            }
        }

        return $rules;
    }

    private function robotsMentions(?string $site): bool
    {
        $path = $this->publicPath . '/robots.txt';

        return $site !== null && is_file($path) && str_contains((string) file_get_contents($path), 'Sitemap: ' . $site . '/' . SitemapGenerator::INDEX_FILE);
    }

    /**
     * robots.txt stays a plain static file. Only the block between the markers is rewritten: the line
     * "Sitemap: https://domain/sitemap.xml" (the index lists the other maps, one line is enough for crawlers).
     * Returns false when the file cannot be written; the maps themselves are still valid.
     */
    private function updateRobots(string $site): bool
    {
        $path = $this->publicPath . '/robots.txt';
        $block = self::MARK_BEGIN . "\n" . $this->languageRules() . 'Sitemap: ' . $site . '/' . SitemapGenerator::INDEX_FILE . "\n" . self::MARK_END . "\n";
        $current = is_file($path) ? (string) file_get_contents($path) : $this->defaultRobots();
        $pattern = '/' . preg_quote(self::MARK_BEGIN, '/') . '.*?' . preg_quote(self::MARK_END, '/') . '\R?/s';
        $next = preg_match($pattern, $current) === 1
            ? preg_replace($pattern, $block, $current)
            : rtrim($current) . "\n\n" . $block;

        if ($next === $current) {
            return true;
        }

        try {
            SitemapPartWriter::atomicWrite($path, (string) $next);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function defaultRobots(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/public/robots.txt');
    }
}
