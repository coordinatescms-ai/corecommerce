<?php

namespace App\Http;

/**
 * POST addresses that cannot carry a CSRF token because a mail program, not the visitor's page, sends the request
 * (the "one-click unsubscribe" of RFC 8058). A module adds the exact pattern of its own address; each such address must be protected
 * by its own secret in the URL. The core adds nothing here.
 */
final class CsrfExemptions
{
    /** @var list<string> */
    private static array $patterns = [];

    /** @param string $pattern a full regular expression for the path, e.g. '#^/unsubscribe/[A-Za-z0-9_-]{32,}$#' */
    public static function add(string $pattern): void
    {
        self::$patterns[] = $pattern;
    }

    public static function matches(string $path): bool
    {
        foreach (self::$patterns as $pattern) {
            if (preg_match($pattern, $path) === 1) {
                return true;
            }
        }

        return false;
    }
}
