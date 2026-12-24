<?php

declare(strict_types=1);

namespace App\Http;

/**
 * The web side of the language addresses, used once by the front controller: reads the language from the address,
 * sends the visitor to the address of their language and prepares the response.
 */
final class LocaleRouting
{
    public function __construct(private LocaleUrl $urls)
    {
    }

    /**
     * Removes the language code from $_SERVER['REQUEST_URI'] (routes know nothing about it).
     *
     * @return ?string the language the address asks for, null when it has none
     */
    public function enter(): ?string
    {
        [$code, $uri] = $this->urls->split((string) ($_SERVER['REQUEST_URI'] ?? '/'));

        if ($code === null) {
            return null;
        }

        $safe = in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true);

        // one address per page: no code for the main language, for switched off languages or before /admin and files
        if ($safe && (!in_array($code, $this->urls->languages(), true) || !$this->urls->localizable($uri))) {
            $this->redirect('/' . ltrim($uri, '/'), 301);
        }

        $_SERVER['REQUEST_URI'] = $uri;

        return in_array($code, $this->urls->languages(), true) ? $code : null;
    }

    /**
     * @param ?string $fromAddress the result of enter()
     * @param string $locale the language of this response
     * @param string $site "https://example.com" without a trailing slash
     */
    public function prepare(?string $fromAddress, string $locale, string $site, bool $secure): void
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string) parse_url($uri, PHP_URL_PATH);

        // the admin panel has no language addresses; the language switch builds its own redirect
        if ($this->urls->languages() === [] || preg_match('#^/(admin|locale)(/|$)#', $path) === 1) {
            return;
        }

        if ($fromAddress === null) {
            // somebody who chose another language and opens a plain page address goes to the address of that language
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html')
                && ($target = $this->urls->add($uri, $locale)) !== $uri) {
                $this->redirect($target, 302);
            }
        } elseif (($_COOKIE['locale'] ?? null) !== $fromAddress) {
            // requests made by scripts have no language in their address: they follow the cookie
            setcookie('locale', $fromAddress, ['expires' => time() + 365 * 24 * 60 * 60, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
        }

        header_register_callback(function () use ($locale): void {
            foreach (headers_list() as $header) {
                if (stripos($header, 'Location: /') === 0) {
                    header('Location: ' . $this->urls->add(substr($header, 10), $locale), true, http_response_code() ?: 302);
                }
            }
        });

        $rewriter = new LocalePageRewriter($this->urls);
        ob_start(static fn (string $html): string => $rewriter->rewrite($html, $locale, $site));
    }

    private function redirect(string $url, int $status): never
    {
        header('Location: ' . $url, true, $status);
        exit;
    }
}
