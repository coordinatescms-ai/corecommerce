<?php

namespace App\Services;

use CoreCommerce\Core\I18n\Translator;

/**
 * Per-block settings of the storefront pages (see AppearanceLayout): whether the block is shown and its heading,
 * per language. A block is shown unless the administrator hid it; an empty heading falls back to the standard one
 * of the translation files.
 */
class BlockSettingsService
{
    public const PREFIX = 'appearance.block.';
    public const TITLE_MAX = 150;

    public function __construct(private SettingsService $settings, private Translator $translator, private LocalizationSettingsService $localization)
    {
    }

    /** Whether the block is shown on its page. Unknown and non-hideable blocks are always shown. */
    public function enabled(string $block): bool
    {
        if (empty(AppearanceLayout::block($block)['toggle'])) {
            return true;
        }

        return ($this->settings->all()[self::PREFIX . $block . '.enabled'] ?? '1') !== '0';
    }

    /** The heading of the block in the current language. */
    public function title(string $block): string
    {
        $default = AppearanceLayout::block($block)['title'] ?? null;

        if ($default === null) {
            return '';
        }

        $stored = trim((string) ($this->settings->all()[self::key($block, $this->translator->getLocale())] ?? ''));

        return $stored !== '' ? $stored : $this->translator->trans($default);
    }

    /** @return string[] */
    public function locales(): array
    {
        return $this->localization->formValues()['locales'];
    }

    /**
     * Values for the admin form of the block.
     *
     * @return array<string,array{enabled: bool, titles: array<string,string>, defaults: array<string,string>}>
     */
    public function formValues(): array
    {
        $stored = $this->settings->all();
        $locales = $this->locales();
        $out = [];

        foreach (AppearanceLayout::blocks() as $block) {
            $key = $block['key'];
            $default = AppearanceLayout::block($key)['title'] ?? null;
            $titles = [];
            $defaults = [];

            if ($default !== null) {
                foreach ($locales as $l) {
                    $titles[$l] = (string) ($stored[self::key($key, $l)] ?? '');
                    $defaults[$l] = $this->translator->trans($default, [], $l);
                }
            }

            $out[$key] = ['enabled' => $this->enabled($key), 'titles' => $titles, 'defaults' => $defaults];
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $input
     * @return array{saved: bool, errors: array<string,string>, params: array<string,array>, values: array{enabled: bool, titles: array<string,string>}}|null null for an unknown block
     */
    public function save(string $block, array $input): ?array
    {
        $definition = AppearanceLayout::block($block);

        if ($definition === null || empty($definition['toggle'])) {
            return null;
        }

        $enabled = ($input['enabled'] ?? '') === '1';
        $errors = [];
        $params = [];
        $titles = [];
        $rows = [self::PREFIX . $block . '.enabled' => $enabled ? '1' : '0'];

        if (isset($definition['title'])) {
            foreach ($this->locales() as $l) {
                $raw = $input['title'][$l] ?? '';
                $text = is_string($raw) ? trim(str_replace("\0", '', $raw)) : '';

                if (mb_strlen($text) > self::TITLE_MAX) {
                    $errors['title.' . $l] = 'error_appearance_length';
                    $params['title.' . $l] = ['max' => self::TITLE_MAX];
                }

                $titles[$l] = $text;
                $rows[self::key($block, $l)] = $text !== '' ? $text : null;
            }
        }

        if ($errors === []) {
            $this->settings->setMany($rows);
        }

        return ['saved' => $errors === [], 'errors' => $errors, 'params' => $params, 'values' => ['enabled' => $enabled, 'titles' => $titles]];
    }

    private static function key(string $block, string $locale): string
    {
        return self::PREFIX . $block . '.title.' . strtolower(str_replace('-', '_', $locale));
    }
}
