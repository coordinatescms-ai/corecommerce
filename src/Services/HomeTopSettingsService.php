<?php

namespace App\Services;

use CoreCommerce\Core\I18n\Translator;

/**
 * The top ("administrative") block of the home page: a heading, a tagline and three cards (icon, title, text).
 * Every text is stored per language; an empty text falls back to the standard text of the translation files,
 * a card without an icon shows its standard emoji.
 */
class HomeTopSettingsService
{
    public const PREFIX = 'appearance.home_top.';
    public const CARDS = [1, 2, 3];
    public const DIRECTORY = 'home';
    public const MAX = ['title' => 150, 'tagline' => 300, 'card_title' => 100, 'card_text' => 300];

    /** the standard texts (translation keys) and emoji */
    private const DEFAULTS = [
        'title' => 'welcome',
        'tagline' => 'home_tagline',
        1 => ['title' => 'home_shipping_title', 'text' => 'home_shipping_text', 'emoji' => "\u{1F30D}"],
        2 => ['title' => 'home_payments_title', 'text' => 'home_payments_text', 'emoji' => "\u{1F512}"],
        3 => ['title' => 'home_quality_title', 'text' => 'home_quality_text', 'emoji' => "\u{2B50}"],
    ];

    public function __construct(private SettingsService $settings, private ImageUploader $images, private LocalizationSettingsService $localization)
    {
    }

    /** @return string[] languages of the texts (the languages enabled in the shop) */
    public function locales(): array
    {
        return $this->localization->formValues()['locales'];
    }

    /**
     * Stored values for the form.
     *
     * @return array{title: array<string,string>, tagline: array<string,string>, cards: array<int,array{icon: ?string, title: array<string,string>, text: array<string,string>}>}
     */
    public function formValues(): array
    {
        $stored = $this->settings->all();
        $locales = $this->locales();
        $text = fn (string $name): array => array_combine($locales, array_map(fn (string $l): string => (string) ($stored[self::key($name, $l)] ?? ''), $locales));
        $cards = [];

        foreach (self::CARDS as $n) {
            $icon = $stored[self::PREFIX . 'card' . $n . '_icon'] ?? null;
            $cards[$n] = [
                'icon' => is_string($icon) && ImageUploader::isValidPath($icon) ? $icon : null,
                'title' => $text('card' . $n . '_title'),
                'text' => $text('card' . $n . '_text'),
            ];
        }

        return ['title' => $text('title'), 'tagline' => $text('tagline'), 'cards' => $cards];
    }

    /**
     * The standard texts of the translation files, to show as placeholders.
     *
     * @return array{title: array<string,string>, tagline: array<string,string>, cards: array<int,array{title: array<string,string>, text: array<string,string>}>}
     */
    public function defaults(Translator $translator): array
    {
        $locales = $this->locales();
        $each = fn (string $key): array => array_combine($locales, array_map(fn (string $l): string => $translator->trans($key, [], $l), $locales));
        $cards = [];

        foreach (self::CARDS as $n) {
            $cards[$n] = ['title' => $each(self::DEFAULTS[$n]['title']), 'text' => $each(self::DEFAULTS[$n]['text'])];
        }

        return ['title' => $each(self::DEFAULTS['title']), 'tagline' => $each(self::DEFAULTS['tagline']), 'cards' => $cards];
    }

    /**
     * What the home page shows in the given language.
     *
     * @return array{title: string, tagline: string, cards: array<int,array{icon: ?string, emoji: string, title: string, text: string}>}
     */
    public function forLocale(string $locale, Translator $translator): array
    {
        $stored = $this->settings->all();
        $pick = function (string $name, string $fallbackKey) use ($stored, $locale, $translator): string {
            $value = trim((string) ($stored[self::key($name, $locale)] ?? ''));

            return $value !== '' ? $value : $translator->trans($fallbackKey, [], $locale);
        };
        $cards = [];

        foreach (self::CARDS as $n) {
            $icon = $stored[self::PREFIX . 'card' . $n . '_icon'] ?? null;
            $cards[] = [
                'icon' => is_string($icon) && ImageUploader::isValidPath($icon) ? $icon : null,
                'emoji' => self::DEFAULTS[$n]['emoji'],
                'title' => $pick('card' . $n . '_title', self::DEFAULTS[$n]['title']),
                'text' => $pick('card' . $n . '_text', self::DEFAULTS[$n]['text']),
            ];
        }

        return ['title' => $pick('title', self::DEFAULTS['title']), 'tagline' => $pick('tagline', self::DEFAULTS['tagline']), 'cards' => $cards];
    }

    /**
     * @param array<string,mixed> $input
     * @param array<string,mixed> $files $_FILES
     * @return array{saved: bool, errors: array<string,string>, params: array<string,array>, values: array}
     */
    public function save(array $input, array $files): array
    {
        $locales = $this->locales();
        $current = $this->formValues();
        $errors = [];
        $params = [];
        $values = $current;

        $read = function (mixed $raw, string $max, string $field, string $locale) use (&$errors, &$params): string {
            $text = is_string($raw) ? trim(str_replace(["\0", "\r\n"], ['', "\n"], $raw)) : '';

            if (mb_strlen($text) > self::MAX[$max]) {
                $errors[$field . '.' . $locale] = 'error_appearance_length';
                $params[$field . '.' . $locale] = ['max' => self::MAX[$max]];
            }

            return $text;
        };

        foreach ($locales as $l) {
            $values['title'][$l] = $read($input['title'][$l] ?? null, 'title', 'title', $l);
            $values['tagline'][$l] = $read($input['tagline'][$l] ?? null, 'tagline', 'tagline', $l);

            foreach (self::CARDS as $n) {
                $values['cards'][$n]['title'][$l] = $read($input['card_title'][$n][$l] ?? null, 'card_title', 'card_title.' . $n, $l);
                $values['cards'][$n]['text'][$l] = $read($input['card_text'][$n][$l] ?? null, 'card_text', 'card_text.' . $n, $l);
            }
        }

        // icons: a new file replaces the stored one, the checkbox removes it
        $newIcons = [];
        $oldIcons = [];

        if ($errors === []) {
            foreach (self::CARDS as $n) {
                $file = $files['icon_' . $n] ?? null;
                $remove = ($input['remove_icon_' . $n] ?? '') === '1';

                if (ImageUploader::hasUpload($file)) {
                    $result = $this->images->store($file, self::DIRECTORY);

                    if ($result['error'] !== null) {
                        $errors['icon_' . $n] = $result['error'];
                        $params['icon_' . $n] = ['size' => ImageUploader::MAX_BYTES / 1048576];
                        continue;
                    }

                    $newIcons[$n] = $result['path'];
                    $oldIcons[$n] = $current['cards'][$n]['icon'];
                    $values['cards'][$n]['icon'] = $result['path'];
                } elseif ($remove && $current['cards'][$n]['icon'] !== null) {
                    $newIcons[$n] = null;
                    $oldIcons[$n] = $current['cards'][$n]['icon'];
                    $values['cards'][$n]['icon'] = null;
                }
            }
        }

        if ($errors !== []) {
            // files stored before the first failed one are not kept
            foreach ($newIcons as $path) {
                $this->images->delete($path);
            }

            foreach (self::CARDS as $n) {
                $values['cards'][$n]['icon'] = $current['cards'][$n]['icon'];
            }

            return ['saved' => false, 'errors' => $errors, 'params' => $params, 'values' => $values];
        }

        $rows = [];

        foreach ($locales as $l) {
            foreach (['title', 'tagline'] as $name) {
                $rows[self::key($name, $l)] = $values[$name][$l] !== '' ? $values[$name][$l] : null;
            }

            foreach (self::CARDS as $n) {
                foreach (['title', 'text'] as $name) {
                    $rows[self::key('card' . $n . '_' . $name, $l)] = $values['cards'][$n][$name][$l] !== '' ? $values['cards'][$n][$name][$l] : null;
                }
            }
        }

        foreach ($newIcons as $n => $path) {
            $rows[self::PREFIX . 'card' . $n . '_icon'] = $path;
        }

        $this->settings->setMany($rows);

        foreach ($oldIcons as $old) {
            $this->images->delete($old);
        }

        return ['saved' => true, 'errors' => [], 'params' => [], 'values' => $values];
    }

    private static function key(string $name, string $locale): string
    {
        return self::PREFIX . $name . '.' . strtolower(str_replace('-', '_', $locale));
    }
}
