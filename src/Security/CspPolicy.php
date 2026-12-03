<?php

namespace App\Security;

/**
 * Content-Security-Policy of the shop. Scripts run only from this site or with the per-request nonce
 * (an inline script must carry nonce="{{ csp_nonce() }}"); there is no 'unsafe-inline' for scripts, so an injected
 * <script> or on*="" handler does not run. The Tailwind styles are a built file of this site. <style> blocks need the nonce too;
 * only style="" attributes stay allowed (style-src-attr), they cannot run code. A plugin or module that loads something else
 * adds its source with allow() before the headers are sent.
 */
class CspPolicy
{
    /** @var array<string,string[]> */
    private array $directives = [
        'default-src' => ["'self'"],
        'script-src' => ["'self'"],
        'style-src' => ["'self'", 'https://fonts.googleapis.com'],
        'style-src-attr' => ["'unsafe-inline'"],
        'font-src' => ["'self'", 'data:', 'https://fonts.gstatic.com'],
        'img-src' => ["'self'", 'data:', 'blob:'],
        'connect-src' => ["'self'"],
        'frame-ancestors' => ["'self'"],
        'base-uri' => ["'self'"],
        'form-action' => ["'self'"],
        'object-src' => ["'none'"],
    ];

    private ?string $nonce = null;

    /** One random value per request: the same one goes to the header and to every inline <script>/<style> of the page. */
    public function nonce(): string
    {
        return $this->nonce ??= rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
    }

    /** Allows one more source in a directive, e.g. allow('img-src', 'https://cdn.example.com'). */
    public function allow(string $directive, string $source): void
    {
        if (!preg_match('/^[a-z\-]+$/', $directive) || !preg_match('/^(\'[a-z\-]+\'|[a-z]+:|https?:\/\/[A-Za-z0-9.*\-]+(:\d{1,5})?(\/[^\s;,]*)?)$/', $source)) {
            throw new \InvalidArgumentException('Invalid CSP directive or source.');
        }

        $this->directives[$directive] ??= ["'self'"];

        if (!in_array($source, $this->directives[$directive], true)) {
            $this->directives[$directive][] = $source;
        }
    }

    public function build(): string
    {
        $parts = [];

        foreach ($this->directives as $name => $sources) {
            if ($name === 'script-src' || $name === 'style-src') {
                $sources[] = "'nonce-" . $this->nonce() . "'";
            }

            $parts[] = $name . ' ' . implode(' ', $sources);
        }

        return implode('; ', $parts);
    }
}
