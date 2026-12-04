<?php

declare(strict_types=1);

namespace App\Http;

use CoreCommerce\Core\Database\DatabaseConnectionException;

/**
 * The last-resort error page. It needs neither the database nor the template engine, because it is shown exactly when they fail.
 * It never prints paths, passwords or stack traces; the details go to the log (storage/logs/php-errors.log).
 * With APP_DEBUG=true the message of the error is added, so the developer sees the reason at once.
 */
final class ErrorPage
{
    public static function register(string $langPath, bool $debug): void
    {
        set_exception_handler(static function (\Throwable $e) use ($langPath, $debug): void {
            error_log('PHP Fatal error:  Uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() . "\n" . $e->getTraceAsString());
            self::render($e, $langPath, $debug);
        });
    }

    public static function render(\Throwable $e, string $langPath, bool $debug): void
    {
        $database = $e instanceof DatabaseConnectionException;
        $t = self::messages($langPath);
        $title = $t[$database ? 'error_db_unavailable_title' : 'error_server_title'] ?? ($database ? 'Cannot connect to the database' : 'Something went wrong');
        $text = $t[$database ? 'error_db_unavailable_text' : 'error_server_text'] ?? '';

        if (!headers_sent()) {
            http_response_code($database ? 503 : 500);
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-store');
            header('Retry-After: 60');
        }

        $h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $detail = $debug ? '<pre style="white-space:pre-wrap;background:#f3f4f6;padding:12px;border-radius:6px;font-size:13px">' . $h($e->getMessage()) . '</pre>' : '';

        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex"><title>' . $h($title) . '</title></head>'
            . '<body style="font-family:system-ui,sans-serif;max-width:640px;margin:15vh auto;padding:0 16px;color:#111827">'
            . '<h1 style="font-size:22px">' . $h($title) . '</h1><p style="line-height:1.5">' . $h($text) . '</p>' . $detail . '</body></html>';
    }

    /** @return array<string, string> the visitor's language when a translation file exists, otherwise English */
    private static function messages(string $langPath): array
    {
        $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''));
        $locale = 'en';

        if (preg_match_all('/\b([a-z]{2})\b/', $accept, $m)) {
            foreach ($m[1] as $code) {
                if (is_file($langPath . '/' . $code . '/messages.php')) {
                    $locale = $code;
                    break;
                }
            }
        }

        $messages = @include $langPath . '/' . $locale . '/messages.php';

        return is_array($messages) ? $messages : [];
    }
}
