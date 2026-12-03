<?php

namespace App\Services;

use App\Seo\SeoTemplate;

/**
 * "SEO templates" block of the General settings: a Title and a Description template per kind of page and per language.
 * An empty template means the built-in default. Keys: seo.<page>.<title|description>.<locale>.
 * The key without a language (seo.<page>.title, saved before the templates became per-language) is still read as the template
 * of every language that has none of its own, and the form shows it in the fields of every language; saving the form replaces it.
 */
class SeoSettingsService
{
    public const PREFIX = 'seo.';
    public const TITLE_MAX = 200;
    public const DESCRIPTION_MAX = 500;

    private const COMMON = ['shop_name', 'slogan'];

    /** page => [masks of the page, built-in default templates] */
    private const PAGES = [
        'home' => ['masks' => [], 'title' => '{shop_name} - {slogan}', 'description' => '{slogan}'],
        'categories' => ['masks' => ['section'], 'title' => '{section} - {shop_name}', 'description' => '{slogan}'],
        'category' => ['masks' => ['name', 'category', 'parent', 'slug', 'description', 'page'], 'title' => '{name} {page} - {shop_name}', 'description' => '{description}'],
        'product' => ['masks' => ['name', 'price', 'category', 'brand', 'slug', 'description'], 'title' => '{name} - {shop_name}', 'description' => '{description}'],
        'content' => ['masks' => ['name', 'slug', 'description'], 'title' => '{name} - {shop_name}', 'description' => '{description}'],
    ];

    public function __construct(private SettingsService $settings, private LocalizationSettingsService $localization)
    {
    }

    /** @return string[] languages the templates are entered for (the languages enabled in the shop) */
    public function locales(): array
    {
        return $this->localization->formValues()['locales'];
    }

    /** @return string[] */
    public static function pages(): array
    {
        return array_keys(self::PAGES);
    }

    /** @return string[] masks the template of the page may use */
    public static function masksOf(string $page): array
    {
        return array_merge(self::PAGES[$page]['masks'], self::COMMON);
    }

    /** Built-in default template of the page ('title' or 'description'). */
    public static function defaultOf(string $page, string $field): string
    {
        return self::PAGES[$page][$field];
    }

    /** The template in force for the language: its own, else the one saved before the templates were per-language, else the built-in default. */
    public function template(string $page, string $field, ?string $locale = null): string
    {
        foreach ($locale !== null ? [self::PREFIX . $page . '.' . $field . '.' . $locale, self::PREFIX . $page . '.' . $field] : [self::PREFIX . $page . '.' . $field] as $key) {
            $stored = $this->settings->get($key);

            if ($stored !== null && trim($stored) !== '') {
                return $stored;
            }
        }

        return self::defaultOf($page, $field);
    }

    /** @return array<string,array<string,array<string,string>>> page => title|description => locale => what the person saved ('' = default) */
    public function formValues(): array
    {
        $stored = $this->settings->all();
        $values = [];

        foreach (self::pages() as $page) {
            foreach (['title', 'description'] as $field) {
                $general = (string) ($stored[self::PREFIX . $page . '.' . $field] ?? '');

                foreach ($this->locales() as $locale) {
                    $own = (string) ($stored[self::PREFIX . $page . '.' . $field . '.' . $locale] ?? '');
                    $values[$page][$field][$locale] = trim($own) !== '' ? $own : $general;
                }
            }
        }

        return $values;
    }

    /**
     * @param array $input raw $_POST, fields "seo_<page>_title[<locale>]" and "seo_<page>_description[<locale>]"
     * @return array{saved: bool, errors: array<string,string>, params: array<string,array>, values: array}
     */
    public function save(array $input): array
    {
        $errors = [];
        $params = [];
        $values = [];
        $rows = [];

        foreach (self::pages() as $page) {
            foreach (['title' => self::TITLE_MAX, 'description' => self::DESCRIPTION_MAX] as $field => $max) {
                $sent = is_array($input['seo_' . $page . '_' . $field] ?? null) ? $input['seo_' . $page . '_' . $field] : [];

                foreach ($this->locales() as $locale) {
                    $name = $page . '_' . $field . '.' . $locale;
                    $raw = is_string($sent[$locale] ?? null) ? trim(preg_replace('/\s+/u', ' ', str_replace("\0", '', $sent[$locale])) ?? '') : '';
                    $values[$page][$field][$locale] = $raw;

                    if (mb_strlen($raw) > $max) {
                        $errors[$name] = 'error_seo_length';
                        $params[$name] = ['max' => $max];
                    } else {
                        $check = SeoTemplate::check($raw, self::masksOf($page));

                        if ($check['braces']) {
                            $errors[$name] = 'error_seo_braces';
                        } elseif ($check['unknown'] !== []) {
                            $errors[$name] = 'error_seo_mask_unknown';
                            $params[$name] = ['masks' => '{' . implode('}, {', $check['unknown']) . '}'];
                        }
                    }

                    $rows[self::PREFIX . $page . '.' . $field . '.' . $locale] = $raw !== '' ? $raw : null;
                }

                // The old template without a language is replaced by the ones of the form (the form showed it in every language).
                $rows[self::PREFIX . $page . '.' . $field] = null;
            }
        }

        if ($errors !== []) {
            return ['saved' => false, 'errors' => $errors, 'params' => $params, 'values' => $values];
        }

        $this->settings->setMany($rows);

        return ['saved' => true, 'errors' => [], 'params' => [], 'values' => $values];
    }
}
