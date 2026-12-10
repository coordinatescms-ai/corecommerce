<?php

declare(strict_types=1);

namespace CoreCommerce\Core\I18n;

/**
 * Finds the languages that are installed as folders: <lang dir>/<code>/messages.php (the texts) and, optionally,
 * <lang dir>/<code>/locale.php (how the language is shown: name, flag, number and date format).
 *
 * A language pack is therefore just a folder to copy: no entry in config.php is needed. An entry in config.php
 * (i18n.locales) always wins over a folder with the same code, so a shop can still change how a language looks.
 *
 * locale.php returns an array; only the known keys are taken and every value is checked, so a damaged file
 * cannot break the shop: such a language simply gets the default look.
 */
final class LocalePacks
{
    /** Language code: "ro", "pt_br" (lowercase letters, an optional underscore part). */
    private const CODE = '/^[a-z]{2,3}(?:_[a-z]{2,4})?$/';

    /**
     * @return array<string,array<string,mixed>> code => display settings (same shape as an i18n.locales entry of config.php)
     */
    public static function discover(string $langDir): array
    {
        $found = [];

        if (!is_dir($langDir)) {
            return $found;
        }

        $dirs = scandir($langDir) ?: [];
        sort($dirs);

        foreach ($dirs as $code) {
            if (preg_match(self::CODE, $code) !== 1) {
                continue;
            }

            $dir = $langDir . DIRECTORY_SEPARATOR . $code;

            if (!is_dir($dir) || !is_file($dir . DIRECTORY_SEPARATOR . 'messages.php')) {
                continue;
            }

            $found[$code] = self::settings($code, $dir . DIRECTORY_SEPARATOR . 'locale.php');
        }

        return $found;
    }

    /** Adds the discovered languages to the configured ones; the configured ones are never changed. */
    public static function merge(array $configured, string $langDir): array
    {
        foreach (self::discover($langDir) as $code => $settings) {
            if (!isset($configured[$code])) {
                $configured[$code] = $settings;
            }
        }

        return $configured;
    }

    /** @return array<string,mixed> */
    private static function settings(string $code, string $file): array
    {
        $defaults = [
            'name' => strtoupper($code),
            'native_name' => strtoupper($code),
            'flag' => '',
            'date_format' => 'Y-m-d',
            'time_format' => 'H:i:s',
            'decimal_point' => '.',
            'thousands_separator' => ',',
            'currency_symbol' => [],
            'currency_symbol_position' => 'before',
        ];

        if (!is_file($file)) {
            return $defaults;
        }

        try {
            $raw = (static function (string $path) {
                return include $path;
            })($file);
        } catch (\Throwable) {
            return $defaults;
        }

        if (!is_array($raw)) {
            return $defaults;
        }

        foreach (['name', 'native_name', 'flag', 'date_format', 'time_format', 'decimal_point', 'thousands_separator'] as $key) {
            if (isset($raw[$key]) && is_string($raw[$key]) && strlen($raw[$key]) <= 64) {
                $defaults[$key] = $raw[$key];
            }
        }

        if (($raw['currency_symbol_position'] ?? '') === 'after') {
            $defaults['currency_symbol_position'] = 'after';
        }

        if (isset($raw['currency_symbol']) && is_array($raw['currency_symbol'])) {
            foreach ($raw['currency_symbol'] as $currency => $symbol) {
                if (is_string($currency) && preg_match('/^[A-Z]{3}$/', $currency) === 1 && is_string($symbol) && strlen($symbol) <= 16) {
                    $defaults['currency_symbol'][$currency] = $symbol;
                }
            }
        }

        return $defaults;
    }
}
