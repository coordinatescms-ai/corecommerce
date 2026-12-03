<?php

declare(strict_types=1);

namespace CoreCommerce\Core\I18n;

class LocaleManager
{
    private string $currentLocale;
    private string $defaultLocale;
    private array $supportedLocales = [];
    private array $localeConfig = [];

    public function __construct(string $defaultLocale, array $supportedLocales = [])
    {
        $this->defaultLocale = $defaultLocale;
        $this->currentLocale = $defaultLocale;
        $this->supportedLocales = $supportedLocales ?: [$defaultLocale];
    }

    public function setLocale(string $locale): bool
    {
        if (!$this->isSupported($locale)) {
            return false;
        }

        $this->currentLocale = $locale;
        return true;
    }

    public function getLocale(): string
    {
        return $this->currentLocale;
    }

    public function getDefaultLocale(): string
    {
        return $this->defaultLocale;
    }

    public function getSupportedLocales(): array
    {
        return $this->supportedLocales;
    }

    public function isSupported(string $locale): bool
    {
        return in_array($locale, $this->supportedLocales, true);
    }

    public function addSupportedLocale(string $locale, array $config = []): void
    {
        if (!in_array($locale, $this->supportedLocales, true)) {
            $this->supportedLocales[] = $locale;
        }

        if (!empty($config)) {
            $this->localeConfig[$locale] = $config;
        }
    }

    public function removeSupportedLocale(string $locale): void
    {
        $key = array_search($locale, $this->supportedLocales, true);
        if ($key !== false) {
            unset($this->supportedLocales[$key]);
            $this->supportedLocales = array_values($this->supportedLocales);
        }

        unset($this->localeConfig[$locale]);
    }

    public function getLocaleConfig(string $locale): array
    {
        return $this->localeConfig[$locale] ?? [];
    }

    public function setLocaleConfig(string $locale, array $config): void
    {
        $this->localeConfig[$locale] = $config;
    }

    public function getLocaleName(string $locale): string
    {
        $config = $this->getLocaleConfig($locale);
        return (string) ($config['name'] ?? $locale);
    }

    public function getLocaleNativeName(string $locale): string
    {
        $config = $this->getLocaleConfig($locale);
        return (string) ($config['native_name'] ?? $locale);
    }

    public function getLocaleFlag(string $locale): string
    {
        $config = $this->getLocaleConfig($locale);
        return (string) ($config['flag'] ?? '');
    }

    public function detectLocaleFromRequest(): string
    {
        $acceptLanguage = (string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '');

        if (empty($acceptLanguage)) {
            return $this->defaultLocale;
        }

        $locales = [];
        preg_match_all('/([a-z]{1,8}(?:-[a-z]{1,8})?)\s*(?:;\s*q\s*=\s*(1(?:\.0{0,3})?|0(?:\.\d{0,3})?))?/i', $acceptLanguage, $matches);

        if (empty($matches[1])) {
            return $this->defaultLocale;
        }

        foreach ($matches[1] as $locale) {
            $locale = strtolower(str_replace('-', '_', $locale));

            if ($this->isSupported($locale)) {
                return $locale;
            }

            $localeParts = explode('_', $locale);
            if (count($localeParts) > 1 && $this->isSupported($localeParts[0])) {
                return $localeParts[0];
            }
        }

        return $this->defaultLocale;
    }

    public function formatNumber(float $number, int $decimals = 2, string $locale = null): string
    {
        $locale = $locale ?? $this->currentLocale;
        $config = $this->getLocaleConfig($locale);

        $decimalPoint = (string) ($config['decimal_point'] ?? '.');
        $thousandsSeparator = (string) ($config['thousands_separator'] ?? ',');

        return number_format($number, $decimals, $decimalPoint, $thousandsSeparator);
    }

    public function formatCurrency(float $amount, string $currency = 'USD', string $locale = null): string
    {
        $locale = $locale ?? $this->currentLocale;
        $config = $this->getLocaleConfig($locale);

        $symbol = $config['currency_symbol'][$currency] ?? $currency;
        $symbolPosition = $config['currency_symbol_position'] ?? 'before';
        $formatted = $this->formatNumber($amount, 2, $locale);

        if ($symbolPosition === 'before') {
            return $symbol . ' ' . $formatted;
        }

        return $formatted . ' ' . $symbol;
    }

    public function formatDate(\DateTimeInterface $date, string $format = null, string $locale = null): string
    {
        $locale = $locale ?? $this->currentLocale;
        $config = $this->getLocaleConfig($locale);

        if ($format === null) {
            $format = $config['date_format'] ?? 'Y-m-d';
        }

        return $date->format($format);
    }

    public function formatTime(\DateTimeInterface $time, string $format = null, string $locale = null): string
    {
        $locale = $locale ?? $this->currentLocale;
        $config = $this->getLocaleConfig($locale);

        if ($format === null) {
            $format = $config['time_format'] ?? 'H:i:s';
        }

        return $time->format($format);
    }

    public function formatDateTime(\DateTimeInterface $dateTime, string $format = null, string $locale = null): string
    {
        $locale = $locale ?? $this->currentLocale;
        $config = $this->getLocaleConfig($locale);

        if ($format === null) {
            $format = ($config['date_format'] ?? 'Y-m-d') . ' ' . ($config['time_format'] ?? 'H:i:s');
        }

        return $dateTime->format($format);
    }
}
