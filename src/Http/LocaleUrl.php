<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Addresses per language: the main language has none ("/products/x"), every other language the shop offers has its
 * code in front ("/de/products/x"). Slugs are the same in every language. Admin, files, sign-in callbacks and payment
 * gateway addresses never get a language.
 */
final class LocaleUrl
{
    private const NEUTRAL = ['admin', 'assets', 'uploads', 'locale', 'auth', 'payment', 'api', 'theme'];

    /**
     * @param string[] $choices languages the shop offers to visitors
     * @param bool $enabled false when visitors cannot choose a language
     */
    public function __construct(private string $main, private array $choices, private bool $enabled = true)
    {
    }

    /** @return string[] languages that have their own addresses */
    public function languages(): array
    {
        return $this->enabled ? array_values(array_diff($this->choices, [$this->main])) : [];
    }

    public function main(): string
    {
        return $this->main;
    }

    /**
     * The language code in front of a request address (also the main one or a switched off one, so the caller can
     * redirect to the plain address) and the address without it.
     *
     * @return array{0: ?string, 1: string}
     */
    public function split(string $uri): array
    {
        if (preg_match('#^/([a-z]{2,3}(?:-[a-z0-9]{2,8})?)(?=/|\?|$)(.*)$#is', $uri, $m) !== 1
            || !in_array($m[1], [...$this->choices, $this->main], true)) {
            return [null, $uri];
        }

        return [$m[1], str_starts_with($m[2], '/') ? $m[2] : '/' . $m[2]];
    }

    /** Whether this local address has a language variant. */
    public function localizable(string $url): bool
    {
        if ($url === '' || $url[0] !== '/' || str_starts_with($url, '//')) {
            return false;
        }

        $path = substr($url, 0, strcspn($url, '?#'));

        // files (sitemap.xml, robots.txt, feeds) are one for all languages
        return !in_array(explode('/', ltrim($path, '/'))[0], self::NEUTRAL, true)
            && preg_match('#\.[a-z0-9]{2,5}$#i', $path) !== 1;
    }

    /** The address of a local page in a language; unchanged for the main language and for addresses without variants. */
    public function add(string $url, ?string $locale): string
    {
        if ($locale === null || !in_array($locale, $this->languages(), true) || !$this->localizable($url) || $this->split($url)[0] !== null) {
            return $url;
        }

        $rest = substr($url, 1);

        return '/' . $locale . ($rest === '' || $rest[0] === '?' || $rest[0] === '#' ? $rest : '/' . $rest);
    }
}
