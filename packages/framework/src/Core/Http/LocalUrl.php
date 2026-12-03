<?php

declare(strict_types=1);

namespace CoreCommerce\Core\Http;

/**
 * An address from the outside (the Referer header, a "return to" field) turned into an address on THIS site.
 * Only the path and the query are kept, so such a value can never send a visitor to another site (open redirect).
 */
final class LocalUrl
{
    public static function fromReferer(mixed $referer, string $fallback = '/'): string
    {
        if (!is_string($referer) || $referer === '' || strlen($referer) > 2048 || preg_match('/[\x00-\x1F\x7F\\\\]/', $referer)) {
            return $fallback;
        }

        $parts = parse_url($referer);

        if ($parts === false) {
            return $fallback;
        }

        $path = $parts['path'] ?? '/';

        // "//host/..." and anything that does not start with a single slash is not a path on this site
        if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//')) {
            return $fallback;
        }

        return $path . (isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '');
    }
}
