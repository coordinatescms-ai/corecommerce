<?php

namespace App\Support;

/**
 * The status of the shop (System → Store status).
 * development: the shop is open to administrators only (visitors see a "site under development" page);
 * release: the shop is open to everyone; maintenance: visitors see "the site is temporarily down", administrators work as usual.
 */
final class StoreMode
{
    public const DEVELOPMENT = 'development';
    public const RELEASE = 'release';
    public const MAINTENANCE = 'maintenance';
    public const ALL = [self::DEVELOPMENT, self::RELEASE, self::MAINTENANCE];

    /** The value stored in settings; the old "open" of Settings → General is the release mode, anything unknown is release too (never lock the shop by accident). */
    public static function normalize(?string $stored): string
    {
        return in_array($stored, self::ALL, true) ? $stored : self::RELEASE;
    }
}
