<?php

declare(strict_types=1);

namespace App\Logging;

/**
 * The application log: one line per event in storage/logs/app-YYYY-MM-DD.log (the file the System -> Logs page shows).
 *
 *   [2026-11-30 11:10:00] ERROR Job #5 (prom.export) failed {"attempt":3,"exception":"RuntimeException: timeout (Client.php:41)"}
 *
 * Levels: error (something broke and needs a person), warning (handled, but look at it), info (a notable fact), debug (only when LOG_LEVEL=debug).
 * LOG_LEVEL in .env sets the lowest level that is written (default info). The context is JSON on the same line; values of keys
 * that look secret (password, token, key, secret, authorization, cookie, card) are replaced by ***, an exception is written as
 * class, message and place without the trace. A day's file older than 30 days is deleted when the first line of a new day is written.
 * Writing a log never throws and never stops the request.
 */
final class Logger
{
    public const LEVELS = ['debug' => 0, 'info' => 1, 'warning' => 2, 'error' => 3];
    public const RETENTION_DAYS = 30;
    private const MESSAGE_MAX = 4000;
    private const CONTEXT_MAX = 2000;
    private const SECRET_KEY = '/pass|secret|token|key|authorization|cookie|card|cvv/i';

    private static ?self $default = null;

    public function __construct(private string $directory, private string $minLevel = 'info')
    {
        $this->minLevel = isset(self::LEVELS[$minLevel]) ? $minLevel : 'info';
    }

    /** The logger of this installation: storage/logs, the level from LOG_LEVEL. */
    public static function default(): self
    {
        if (self::$default === null) {
            $level = strtolower((string) ($_ENV['LOG_LEVEL'] ?? getenv('LOG_LEVEL') ?: 'info'));
            self::$default = new self((defined('STORAGE_PATH') ? STORAGE_PATH : sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'logs', $level);
        }

        return self::$default;
    }

    /** @param array<string, mixed> $context */
    public function error(string $message, array $context = []): void
    {
        $this->log('error', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function warning(string $message, array $context = []): void
    {
        $this->log('warning', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function info(string $message, array $context = []): void
    {
        $this->log('info', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function debug(string $message, array $context = []): void
    {
        $this->log('debug', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function log(string $level, string $message, array $context = []): void
    {
        if (!isset(self::LEVELS[$level]) || self::LEVELS[$level] < self::LEVELS[$this->minLevel]) {
            return;
        }

        try {
            $line = '[' . date('Y-m-d H:i:s') . '] ' . strtoupper($level) . ' ' . $this->oneLine($message, self::MESSAGE_MAX);
            $json = $context === [] ? '' : $this->encode($context);
            $line .= $json !== '' ? ' ' . $json : '';
            $this->write($line . "\n");
        } catch (\Throwable) {
            // a log must never break the page
        }
    }

    /** @param array<string, mixed> $context */
    private function encode(array $context): string
    {
        $clean = [];

        foreach ($context as $key => $value) {
            $key = (string) $key;
            $clean[$key] = preg_match(self::SECRET_KEY, $key) === 1 ? '***' : $this->value($value);
        }

        $json = (string) json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return $this->oneLine(mb_strlen($json) > self::CONTEXT_MAX ? mb_substr($json, 0, self::CONTEXT_MAX) . '…' : $json, self::CONTEXT_MAX + 1);
    }

    private function value(mixed $value): mixed
    {
        if ($value instanceof \Throwable) {
            return $value::class . ': ' . $this->oneLine($value->getMessage(), 500) . ' (' . basename($value->getFile()) . ':' . $value->getLine() . ')';
        }

        if (is_array($value)) {
            $out = [];

            foreach ($value as $k => $v) {
                $out[$k] = is_string($k) && preg_match(self::SECRET_KEY, $k) === 1 ? '***' : $this->value($v);
            }

            return $out;
        }

        if (is_object($value)) {
            return $value::class;
        }

        return is_string($value) ? $this->oneLine($value, 500) : $value;
    }

    private function oneLine(string $text, int $max): string
    {
        $text = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', mb_scrub($text, 'UTF-8'));

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max) . '…' : $text;
    }

    private function write(string $line): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            return;
        }

        $file = $this->directory . DIRECTORY_SEPARATOR . 'app-' . date('Y-m-d') . '.log';
        $new = !is_file($file);
        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);

        if ($new) {
            $this->prune();
        }
    }

    /** Deletes the day files older than the retention. */
    private function prune(): void
    {
        $limit = time() - self::RETENTION_DAYS * 86400;

        foreach (glob($this->directory . DIRECTORY_SEPARATOR . 'app-????-??-??.log') ?: [] as $path) {
            if (!is_link($path) && is_file($path) && (int) filemtime($path) < $limit) {
                @unlink($path);
            }
        }
    }
}
