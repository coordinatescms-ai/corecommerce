<?php

declare(strict_types=1);

namespace App\Update;

/**
 * Which files of the project an update package may contain.
 *
 * The same rule is used by the release tool (bin/release collects exactly these files) and by the installer (a package with
 * a file outside the zones is refused as a whole, even if it is signed). Never part of a package: .env, config.php (the
 * owner's settings), storage/, public/uploads/, plugins/ (they have their own installer), user themes and modules.
 */
final class UpdatePaths
{
    /** Folders the core owns (the path starts with one of them). */
    public const ZONES = [
        'src/', 'packages/framework/', 'vendor/', 'themes/default/', 'themes/modern/', 'themes/minimal/', 'bin/', 'bootstrap/', 'scripts/cron/',
        'database/migrations/', 'database/rollbacks/', 'modules/Mailer/', 'public/assets/',
    ];

    /** Single files the core owns. */
    public const FILES = ['public/index.php', 'cron_manager.php', 'version.json', 'composer.json', 'composer.lock', 'database/schema.sql'];

    public const MAX_PATH = 240;
    public const MAX_DEPTH = 20;

    /** Is this a safe relative path inside a zone the core owns? */
    public static function isManaged(string $path): bool
    {
        if (!self::isSafe($path)) {
            return false;
        }

        // pages of the web root other than index.php, and any PHP inside the public assets, are never shipped
        if (str_starts_with($path, 'public/assets/') && preg_match('/\.(php\d?|phtml|phar|pht|inc)$/i', $path)) {
            return false;
        }

        if (in_array($path, self::FILES, true)) {
            return true;
        }

        foreach (self::ZONES as $zone) {
            if (str_starts_with($path, $zone) && strlen($path) > strlen($zone)) {
                return true;
            }
        }

        return false;
    }

    /** A relative path with plain segments only: no "..", no absolute path, no backslash, no hidden files (except .htaccess). */
    public static function isSafe(string $path): bool
    {
        if ($path === '' || strlen($path) > self::MAX_PATH || !preg_match('#^[A-Za-z0-9._\-@+~/]+$#', $path) || str_starts_with($path, '/') || str_ends_with($path, '/')) {
            return false;
        }

        $segments = explode('/', $path);

        if (count($segments) > self::MAX_DEPTH) {
            return false;
        }

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || ($segment[0] === '.' && $segment !== '.htaccess')) {
                return false;
            }
        }

        return true;
    }

    /** Absolute path of the project root. */
    public static function root(): string
    {
        return dirname(__DIR__, 2);
    }
}
