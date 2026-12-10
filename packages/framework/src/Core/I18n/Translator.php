<?php

declare(strict_types=1);

namespace CoreCommerce\Core\I18n;

class Translator
{
    /** The language that has every text; used when the chosen language lacks one. */
    private const FALLBACK_LOCALE = 'en';

    private string $locale;
    private string $translationsPath;
    private array $translations = [];
    private array $loadedFiles = [];
    /** @var string[] extra translation roots (plugins, modules): <dir>/<locale>/<file>.php */
    private array $extraPaths = [];

    public function __construct(string $locale, string $translationsPath)
    {
        $this->locale = $locale;
        $this->translationsPath = $translationsPath;
    }

    /** Adds a translation root of a plugin/module. Its files extend (never replace) the core ones. */
    public function addPath(string $dir): void
    {
        if (!in_array($dir, $this->extraPaths, true)) {
            $this->extraPaths[] = $dir;
            $this->loadedFiles = [];
            $this->translations = [];
        }
    }

    public function setLocale(string $locale): void
    {
        $this->locale = $locale;
        $this->loadedFiles = [];
        $this->translations = [];
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function trans(string $key, array $replace = [], string $locale = null): string
    {
        $locale = $locale ?? $this->locale;
        $line = $this->getLine($key, $locale);

        // A text that a language does not have yet (a newer core, an older language pack) is shown in English, not as a raw key.
        if ($line === null && $locale !== self::FALLBACK_LOCALE) {
            $line = $this->getLine($key, self::FALLBACK_LOCALE);
        }

        if ($line === null) {
            return $key;
        }

        return $this->makeReplacements($line, $replace);
    }

    private function getLine(string $key, string $locale): ?string
    {
        $parts = explode('.', $key);

        if (count($parts) === 1) {
            $file = 'messages';
            $segments = $parts;
        } else {
            $file = $parts[0];
            $segments = array_slice($parts, 1);
        }

        $this->loadTranslationFile($file, $locale);

        if (!isset($this->translations[$locale][$file])) {
            return null;
        }

        $value = $this->translations[$locale][$file];

        foreach ($segments as $segment) {
            if (!is_array($value) || !isset($value[$segment])) {
                return null;
            }
            $value = $value[$segment];
        }

        return $value;
    }

    private function loadTranslationFile(string $file, string $locale): void
    {
        $cacheKey = $locale . '.' . $file;

        if (isset($this->loadedFiles[$cacheKey])) {
            return;
        }

        $merged = null;

        foreach (array_merge([$this->translationsPath], $this->extraPaths) as $root) {
            $filePath = $root . DIRECTORY_SEPARATOR . $locale . DIRECTORY_SEPARATOR . $file . '.php';

            if (!is_file($filePath)) {
                continue;
            }

            $translations = require $filePath;

            if (is_array($translations)) {
                $merged = $merged === null ? $translations : array_replace_recursive($translations, $merged);
            }
        }

        if ($merged !== null) {
            $this->translations[$locale][$file] = $merged;
        }

        $this->loadedFiles[$cacheKey] = true;
    }

    private function makeReplacements(string $line, array $replace): string
    {
        foreach ($replace as $key => $value) {
            // a key may be a number and a value a number: the text of both is what is replaced
            $key = (string) $key;
            $value = (string) $value;
            $line = str_replace(
                [':' . $key, ':' . strtoupper($key), ':' . ucfirst($key)],
                [$value, strtoupper($value), ucfirst($value)],
                $line
            );
        }

        return $line;
    }

    public function choice(string $key, int $number, array $replace = [], string $locale = null): string
    {
        $line = $this->trans($key, $replace, $locale);

        if (is_array($line)) {
            return $this->choose($line, $number, $locale);
        }

        return $line;
    }

    private function choose(array $lines, int $number, string $locale): string
    {
        $locale = $locale ?? $this->locale;

        if (isset($lines[$number])) {
            return $lines[$number];
        }

        return $lines[0] ?? '';
    }

    public function addTranslations(string $locale, string $file, array $translations): void
    {
        if (!isset($this->translations[$locale])) {
            $this->translations[$locale] = [];
        }

        if (!isset($this->translations[$locale][$file])) {
            $this->translations[$locale][$file] = [];
        }

        $this->translations[$locale][$file] = array_merge(
            $this->translations[$locale][$file],
            $translations
        );
    }

    public function getAvailableLocales(): array
    {
        $locales = [];

        if (!is_dir($this->translationsPath)) {
            return $locales;
        }

        $dirs = scandir($this->translationsPath);

        foreach ($dirs as $dir) {
            if ($dir !== '.' && $dir !== '..' && is_dir($this->translationsPath . DIRECTORY_SEPARATOR . $dir)) {
                $locales[] = $dir;
            }
        }

        return $locales;
    }
}
