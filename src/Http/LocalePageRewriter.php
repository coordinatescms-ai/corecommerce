<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Makes a finished HTML page speak the addresses of its language, so that no theme has to know about them: links and
 * forms, the canonical address, Open Graph and structured data get the language code, and the page lists its variants
 * (hreflang).
 */
final class LocalePageRewriter
{
    public function __construct(private LocaleUrl $urls)
    {
    }

    /** @param string $site "https://example.com" without a trailing slash */
    public function rewrite(string $html, string $locale, string $site): string
    {
        if (!str_contains($html, '<html') || $this->urls->languages() === []) {
            return $html;
        }

        $alternates = $this->alternates($html, $site);

        if ($locale !== $this->urls->main()) {
            $html = $this->replace('#(<(?:a|form|area)\b[^<>]*?\s(?:href|action)=")(/[^"]*)(")#i', $html, fn (array $m): string => $m[1] . $this->urls->add($m[2], $locale) . $m[3]);
            $html = $this->replace('#(<button\b[^<>]*?\sformaction=")(/[^"]*)(")#i', $html, fn (array $m): string => $m[1] . $this->urls->add($m[2], $locale) . $m[3]);
            $html = $this->replace(
                '#(<link\b[^<>]*?\srel="(?:canonical|next|prev)"[^<>]*?\shref="|<meta\b[^<>]*?\sproperty="og:url"[^<>]*?\scontent=")([^"]*)(")#i',
                $html,
                fn (array $m): string => $m[1] . $this->absolute($m[2], $locale, $site) . $m[3]
            );
            $html = $this->replace('#(<script\b[^<>]*type="application/ld\+json"[^<>]*>)(.*?)(</script>)#is', $html, fn (array $m): string => $m[1] . $this->structured($m[2], $locale, $site) . $m[3]);
        }

        if ($alternates !== '') {
            $position = stripos($html, '</head>');
            $html = $position === false ? $html : substr($html, 0, $position) . $alternates . substr($html, $position);
        }

        return $html;
    }

    /** The hreflang list of an indexable page, built from its canonical address before that address is rewritten. */
    private function alternates(string $html, string $site): string
    {
        if (preg_match('#<meta\b[^<>]*?name="robots"[^<>]*?noindex#i', $html) === 1
            || preg_match('#<link\b[^<>]*?\srel="canonical"[^<>]*?\shref="([^"]*)"#i', $html, $m) !== 1) {
            return '';
        }

        $path = $this->local($m[1], $site);

        if ($path === null || !$this->urls->localizable($path)) {
            return '';
        }

        $main = $this->urls->main();
        $links = '';

        foreach ([$main, ...$this->urls->languages()] as $code) {
            $links .= '    <link rel="alternate" hreflang="' . $code . '" href="' . $site . $this->urls->add($path, $code) . '">' . "\n";
        }

        return $links . '    <link rel="alternate" hreflang="x-default" href="' . $site . $path . '">' . "\n";
    }

    private function local(string $url, string $site): ?string
    {
        if (str_starts_with($url, $site . '/')) {
            return substr($url, strlen($site));
        }

        return str_starts_with($url, '/') && !str_starts_with($url, '//') ? $url : null;
    }

    private function absolute(string $url, string $locale, string $site): string
    {
        $path = $this->local($url, $site);

        if ($path === null) {
            return $url;
        }

        return ($path === $url ? '' : $site) . $this->urls->add($path, $locale);
    }

    /** Addresses of this site inside JSON-LD, written with plain or escaped slashes. */
    private function structured(string $json, string $locale, string $site): string
    {
        foreach ([$site, str_replace('/', '\\/', $site)] as $base) {
            $slash = str_contains($base, '\\/') ? '\\/' : '/';
            $json = $this->replace(
                '#"' . preg_quote($base, '#') . '(' . preg_quote($slash, '#') . '[^"]*)?"#',
                $json,
                function (array $m) use ($base, $slash, $locale): string {
                    $path = str_replace('\\/', '/', $m[1] ?? '');

                    if ($path === '' || $path === '/') {
                        return $m[0];
                    }

                    return '"' . $base . str_replace('/', $slash, $this->urls->add($path, $locale)) . '"';
                }
            );
        }

        return $json;
    }

    private function replace(string $pattern, string $subject, callable $callback): string
    {
        return preg_replace_callback($pattern, $callback, $subject) ?? $subject;
    }
}
