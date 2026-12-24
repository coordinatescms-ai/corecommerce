<?php

namespace App\Seo\Sitemap;

/**
 * Writes the maps of one type. Fewer addresses than the limit: sitemap-products.xml; more: sitemap-products-1.xml, -2.xml, ...
 * (the single file of a small catalog is renamed when the second part appears, so names stay stable for small shops).
 */
final class SitemapPartWriter
{
    private const NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';

    /** @var resource|null */
    private $handle = null;
    private string $tmp = '';
    private int $inPart = 0;
    private int $part = 0;
    /** @var array<int,array{file: string, urls: int}> */
    private array $parts = [];

    public function __construct(private string $directory, private string $base, private int $limit)
    {
    }

    /** @param array<string,string> $alternates hreflang => address of the same page */
    public function add(string $loc, ?string $lastmod, array $alternates = []): void
    {
        if ($this->handle === null) {
            $this->open();
        } elseif ($this->inPart >= $this->limit) {
            $this->close();
            $this->open();
        }

        $links = '';

        foreach ($alternates as $language => $href) {
            $links .= '<xhtml:link rel="alternate" hreflang="' . SitemapGenerator::e($language) . '" href="' . SitemapGenerator::e($href) . '"/>';
        }

        fwrite($this->handle, '  <url><loc>' . SitemapGenerator::e($loc) . '</loc>' . ($lastmod !== null ? '<lastmod>' . $lastmod . '</lastmod>' : '') . $links . '</url>' . "\n");
        $this->inPart++;
    }

    /** @return array<int,array{file: string, urls: int}> */
    public function finish(): array
    {
        $this->close();

        // one part only: the name without a number
        if (count($this->parts) === 1) {
            $final = $this->base . '.xml';
            rename($this->directory . '/' . $this->parts[0]['file'], $this->directory . '/' . $final);
            $this->parts[0]['file'] = $final;
        }

        return $this->parts;
    }

    private function open(): void
    {
        $this->part++;
        $this->tmp = $this->directory . '/' . $this->base . '-' . $this->part . '.xml.tmp';
        $handle = fopen($this->tmp, 'wb');

        if ($handle === false) {
            throw new \RuntimeException('sitemap_error_not_writable');
        }

        $this->handle = $handle;
        $this->inPart = 0;
        fwrite($this->handle, '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="' . self::NS . '" xmlns:xhtml="http://www.w3.org/1999/xhtml">' . "\n");
    }

    private function close(): void
    {
        if ($this->handle === null) {
            return;
        }

        fwrite($this->handle, '</urlset>' . "\n");
        fclose($this->handle);
        $this->handle = null;
        $final = $this->directory . '/' . $this->base . '-' . $this->part . '.xml';

        if (!rename($this->tmp, $final)) {
            throw new \RuntimeException('sitemap_error_not_writable');
        }

        $this->parts[] = ['file' => basename($final), 'urls' => $this->inPart];
    }

    public static function atomicWrite(string $path, string $content): void
    {
        $tmp = $path . '.tmp';

        if (file_put_contents($tmp, $content) === false || !rename($tmp, $path)) {
            @unlink($tmp);

            throw new \RuntimeException('sitemap_error_not_writable');
        }
    }
}
