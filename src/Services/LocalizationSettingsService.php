<?php

namespace App\Services;

use App\Support\MeasureUnits;
use CoreCommerce\Core\I18n\LocaleManager;

/**
 * The "Localization" block of the General settings: default language, languages offered to visitors,
 * "only the administrator changes the language", time zone and units of measure.
 */
class LocalizationSettingsService
{
    public const PREFIX = 'general.';

    public function __construct(private SettingsService $settings, private LocaleManager $locales, private string $fallbackTimezone = 'UTC')
    {
    }

    /** @return array{default_locale: string, locales: string[], admin_only: bool, timezone: string, weight_unit: string, dimension_unit: string} */
    public function formValues(): array
    {
        $stored = $this->settings->all();
        $supported = $this->locales->getSupportedLocales();
        $default = $stored[self::PREFIX . 'default_locale'] ?? null;
        $default = is_string($default) && in_array($default, $supported, true) ? $default : $this->locales->getDefaultLocale();
        $enabled = array_values(array_intersect($supported, explode(',', (string) ($stored[self::PREFIX . 'locales'] ?? ''))));

        if ($enabled === []) {
            $enabled = $supported;
        }

        if (!in_array($default, $enabled, true)) {
            $enabled[] = $default;
        }

        $timezone = $stored[self::PREFIX . 'timezone'] ?? null;
        $weight = $stored[MeasureUnits::WEIGHT_KEY] ?? null;
        $dimension = $stored[MeasureUnits::DIMENSION_KEY] ?? null;

        return [
            'default_locale' => $default,
            'locales' => $enabled,
            'admin_only' => ($stored[self::PREFIX . 'locale_admin_only'] ?? '0') === '1',
            'timezone' => is_string($timezone) && self::isTimezone($timezone) ? $timezone : (self::isTimezone($this->fallbackTimezone) ? $this->fallbackTimezone : 'UTC'),
            'weight_unit' => isset(MeasureUnits::WEIGHT[$weight ?? '']) ? $weight : 'kg',
            'dimension_unit' => isset(MeasureUnits::DIMENSION[$dimension ?? '']) ? $dimension : 'cm',
        ];
    }

    public function timezone(): string
    {
        return $this->formValues()['timezone'];
    }

    public static function isTimezone(string $zone): bool
    {
        return in_array($zone, \DateTimeZone::listIdentifiers(), true);
    }

    /** @return string[] */
    public static function timezones(): array
    {
        return \DateTimeZone::listIdentifiers();
    }

    /**
     * @return array{saved: bool, errors: array<string,string>, values: array}
     */
    public function save(array $input): array
    {
        $supported = $this->locales->getSupportedLocales();
        $text = fn (string $name): string => is_string($input[$name] ?? null) ? trim(str_replace("\0", '', $input[$name])) : '';
        $errors = [];
        $posted = is_array($input['locales'] ?? null) ? array_filter($input['locales'], 'is_string') : [];

        $values = [
            'default_locale' => $text('default_locale'),
            'locales' => array_values(array_intersect($supported, $posted)),
            'admin_only' => ($input['locale_admin_only'] ?? '') === '1',
            'timezone' => $text('timezone'),
            'weight_unit' => $text('weight_unit'),
            'dimension_unit' => $text('dimension_unit'),
        ];

        if (!in_array($values['default_locale'], $supported, true)) {
            $errors['default_locale'] = 'error_locale_default_invalid';
        } elseif (!in_array($values['default_locale'], $values['locales'], true)) {
            $errors['locales'] = 'error_locale_default_not_enabled';
        }

        if (!self::isTimezone($values['timezone'])) {
            $errors['timezone'] = 'error_timezone_invalid';
        }

        if (!isset(MeasureUnits::WEIGHT[$values['weight_unit']])) {
            $errors['weight_unit'] = 'error_unit_invalid';
        }

        if (!isset(MeasureUnits::DIMENSION[$values['dimension_unit']])) {
            $errors['dimension_unit'] = 'error_unit_invalid';
        }

        if ($errors !== []) {
            return ['saved' => false, 'errors' => $errors, 'values' => $values];
        }

        $this->settings->setMany([
            self::PREFIX . 'default_locale' => $values['default_locale'],
            self::PREFIX . 'locales' => implode(',', $values['locales']),
            self::PREFIX . 'locale_admin_only' => $values['admin_only'] ? '1' : '0',
            self::PREFIX . 'timezone' => $values['timezone'],
            MeasureUnits::WEIGHT_KEY => $values['weight_unit'],
            MeasureUnits::DIMENSION_KEY => $values['dimension_unit'],
        ]);

        return ['saved' => true, 'errors' => [], 'values' => $values];
    }
}
