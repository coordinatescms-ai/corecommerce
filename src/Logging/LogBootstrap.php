<?php

declare(strict_types=1);

namespace App\Logging;

/**
 * Sends the PHP error log (every error_log() call, warnings, notices and the fatal errors that PHP itself reports) to
 * storage/logs/php-errors.log, so the System -> Logs page shows it. Called first thing by the web entry point and by bootstrap/cron.php.
 *
 * LOG_PHP_ERRORS=false in .env leaves the hosting's own error log as it is. When the folder is not writable nothing changes either.
 * The file is rotated to php-errors.log.1 when it passes 5 MB (one old file is kept).
 */
final class LogBootstrap
{
    public const FILE = 'php-errors.log';
    public const MAX_BYTES = 5242880;

    public static function register(string $directory): bool
    {
        $off = strtolower((string) ($_ENV['LOG_PHP_ERRORS'] ?? getenv('LOG_PHP_ERRORS') ?: 'true'));

        if (in_array($off, ['false', '0', 'no', 'off'], true)) {
            return false;
        }

        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            return false;
        }

        $file = $directory . DIRECTORY_SEPARATOR . self::FILE;

        if (is_file($file) ? !is_writable($file) : !is_writable($directory)) {
            return false;
        }

        if (is_file($file) && (int) @filesize($file) > self::MAX_BYTES) {
            @rename($file, $file . '.1');
        }

        ini_set('log_errors', '1');
        ini_set('error_log', $file);

        return true;
    }
}
