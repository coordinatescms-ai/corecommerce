<?php

namespace App\Themes;

use App\Services\SettingsService;

/** Discovers themes and validates the theme.json contract before any file is changed. */
final class ThemeCatalog
{
    public const SLUG_PATTERN = '/^[a-z0-9][a-z0-9-]{1,48}$/';

    public function __construct(private string $themesDir, private SettingsService $settings)
    {
    }

    public function all(): array
    {
        $themes = [];

        foreach (is_dir($this->themesDir) ? (scandir($this->themesDir) ?: []) : [] as $slug) {
            if (!preg_match(self::SLUG_PATTERN, $slug)) {
                continue;
            }

            $theme = $this->find($slug);

            if ($theme !== null) {
                $themes[$slug] = $theme;
            }
        }

        ksort($themes);

        return $themes;
    }

    public function find(string $slug): ?array
    {
        if (!preg_match(self::SLUG_PATTERN, $slug)) {
            return null;
        }

        $path = $this->themesDir . DIRECTORY_SEPARATOR . $slug;
        $manifestPath = $path . DIRECTORY_SEPARATOR . 'theme.json';

        if (is_link($path) || !is_dir($path) || is_link($manifestPath) || !is_file($manifestPath) || filesize($manifestPath) > 65536) {
            return null;
        }

        $json = file_get_contents($manifestPath);
        $decoded = is_string($json) ? json_decode($json, true) : null;
        $result = is_array($decoded) ? $this->validateManifest($decoded, $slug) : null;

        if ($result === null) {
            return null;
        }

        $result['slug'] = $slug;
        $result['path'] = $path;
        $result['values'] = $this->settingsFor($slug, $result['settings']);

        return $result;
    }

    /** Validates a manifest and returns normalized fields, or null when it is unsafe/unsupported. */
    public function validateManifest(array $data, string $slug): ?array
    {
        if (!preg_match(self::SLUG_PATTERN, $slug) || array_is_list($data)) {
            return null;
        }

        $name = $this->text($data['name'] ?? null, 100);
        $description = $this->text($data['description'] ?? '', 500);
        $version = $data['version'] ?? null;
        $author = $this->text($data['author'] ?? '', 100);
        $parent = $data['parent'] ?? null;

        if ($name === null || $name === '' || $description === null || $author === null || !is_string($version)
            || !preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}(?:[-+][0-9A-Za-z.\-]{1,30})?$/', $version)
            || ($parent !== null && (!is_string($parent) || !preg_match(self::SLUG_PATTERN, $parent) || $parent === $slug))) {
            return null;
        }

        $settings = $this->validateDefinitions($data['settings'] ?? []);

        if ($settings === null) {
            return null;
        }

        return [
            'name' => $name,
            'description' => $description,
            'version' => $version,
            'author' => $author,
            'parent' => $parent,
            'settings' => $settings,
        ];
    }

    public function updateDetails(string $slug, array $input): array
    {
        $theme = $this->find($slug);

        if ($theme === null) {
            return ['ok' => false, 'error' => 'error_theme_not_found', 'values' => []];
        }

        $name = $this->text($input['name'] ?? null, 100);
        $description = $this->text($input['description'] ?? null, 500);
        $parent = $input['parent'] ?? '';
        $parent = $parent === '' ? null : $parent;
        $errors = [];

        if ($name === null || $name === '') {
            $errors['name'] = 'error_theme_name';
        }

        if ($description === null) {
            $errors['description'] = 'error_theme_description';
        }

        if ($parent !== null) {
            if (!is_string($parent) || !preg_match(self::SLUG_PATTERN, $parent) || $parent === $slug || $this->find($parent) === null) {
                $errors['parent'] = 'error_theme_parent';
            } elseif ($this->wouldCycle($slug, $parent)) {
                $errors['parent'] = 'error_theme_parent_cycle';
            }
        }

        if ($errors !== []) {
            return ['ok' => false, 'error' => 'error_theme_form_invalid', 'errors' => $errors, 'values' => [
                'name' => is_string($input['name'] ?? null) ? $input['name'] : '',
                'description' => is_string($input['description'] ?? null) ? $input['description'] : '',
                'parent' => is_string($input['parent'] ?? null) ? $input['parent'] : '',
            ]];
        }

        $manifestPath = $theme['path'] . DIRECTORY_SEPARATOR . 'theme.json';
        $raw = json_decode((string) file_get_contents($manifestPath), true);
        $raw = is_array($raw) ? $raw : [];
        $raw['name'] = $name;
        $raw['description'] = $description;
        $raw['parent'] = $parent;

        if (!$this->writeManifest($theme['path'], $raw)) {
            return ['ok' => false, 'error' => 'error_theme_write_failed', 'values' => []];
        }

        return ['ok' => true];
    }

    public function saveOptions(string $slug, array $input): array
    {
        $theme = $this->find($slug);

        if ($theme === null) {
            return ['ok' => false, 'error' => 'error_theme_not_found', 'errors' => []];
        }

        $definitions = $theme['settings'];
        $values = [];
        $errors = [];
        $allowed = array_column($definitions, 'key');

        foreach (array_keys($input) as $key) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                $errors['_form'] = 'error_theme_setting_unknown';
                break;
            }
        }

        foreach ($definitions as $definition) {
            $key = $definition['key'];
            $candidate = $input[$key] ?? ($definition['type'] === 'checkbox' ? '0' : null);
            $normalized = $this->validateValue($candidate, $definition);

            if ($normalized === null) {
                $errors[$key] = 'error_theme_setting_value';
            } else {
                $values[$key] = $normalized;
            }
        }

        if ($errors !== []) {
            $displayValues = [];

            foreach ($definitions as $definition) {
                $key = $definition['key'];
                $candidate = $input[$key] ?? $definition['default'];
                $displayValues[$key] = is_scalar($candidate) || $candidate === null ? $candidate : $definition['default'];
            }

            return ['ok' => false, 'error' => 'error_theme_form_invalid', 'errors' => $errors, 'values' => $displayValues];
        }

        try {
            $this->settings->setMany(['theme.options.' . $slug => json_encode($values, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        } catch (\Throwable $e) {
            error_log('Theme settings could not be saved: ' . $e->getMessage());

            return ['ok' => false, 'error' => 'error_theme_write_failed', 'errors' => [], 'values' => $input];
        }

        return ['ok' => true];
    }

    public function settingsFor(string $slug, array $definitions): array
    {
        $stored = json_decode((string) $this->settings->get('theme.options.' . $slug, ''), true);
        $stored = is_array($stored) ? $stored : [];
        $values = [];

        foreach ($definitions as $definition) {
            $value = $stored[$definition['key']] ?? $definition['default'];
            $validated = $this->validateValue($value, $definition);
            $values[$definition['key']] = $validated ?? $definition['default'];
        }

        return $values;
    }

    public function activeSlug(): string
    {
        $stored = $this->settings->get('theme.active', 'default');

        return is_string($stored) && $this->find($stored) !== null ? $stored : 'default';
    }

    public function activate(string $slug): bool
    {
        if ($this->find($slug) === null) {
            return false;
        }

        $this->settings->setMany(['theme.active' => $slug]);

        return true;
    }

    public function delete(string $slug): array
    {
        $theme = $this->find($slug);

        if ($theme === null) {
            return ['ok' => false, 'error' => 'error_theme_not_found'];
        }

        if ($slug === 'default') {
            return ['ok' => false, 'error' => 'error_theme_default_delete'];
        }

        if ($this->activeSlug() === $slug) {
            return ['ok' => false, 'error' => 'error_theme_active_delete'];
        }

        foreach ($this->all() as $other) {
            if (($other['parent'] ?? null) === $slug) {
                return ['ok' => false, 'error' => 'error_theme_parent_delete'];
            }
        }

        $this->removeTree($theme['path']);
        $this->settings->setMany(['theme.options.' . $slug => null]);

        return ['ok' => true];
    }

    public function themesDir(): string
    {
        return $this->themesDir;
    }

    /** Child views are searched first, followed by each validated parent, then the built-in fallback. */
    public function viewPaths(string $slug): array
    {
        $paths = [];
        $seen = [];
        $current = $slug;

        while ($current !== null && !isset($seen[$current])) {
            $seen[$current] = true;
            $theme = $this->find($current);

            if ($theme === null) {
                break;
            }

            $views = $theme['path'] . DIRECTORY_SEPARATOR . 'views';

            if (is_dir($views)) {
                $paths[] = $views;
            }

            $paths[] = $theme['path'];
            $current = $theme['parent'];
        }

        $default = $this->find('default');

        if ($default !== null) {
            $defaultViews = $default['path'] . DIRECTORY_SEPARATOR . 'views';

            if (is_dir($defaultViews) && !in_array($defaultViews, $paths, true)) {
                $paths[] = $defaultViews;
            }

            if (!in_array($default['path'], $paths, true)) {
                $paths[] = $default['path'];
            }
        }

        return $paths;
    }

    private function validateDefinitions(mixed $definitions): ?array
    {
        if (!is_array($definitions) || !array_is_list($definitions) || count($definitions) > 30) {
            return null;
        }

        $result = [];
        $seen = [];
        $types = ['text', 'textarea', 'color', 'number', 'url', 'checkbox', 'select'];

        foreach ($definitions as $item) {
            if (!is_array($item) || array_is_list($item)) {
                return null;
            }

            $key = $item['key'] ?? null;
            $type = $item['type'] ?? null;
            $label = $item['label'] ?? null;
            $hint = $item['hint'] ?? '';

            if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{0,39}$/', $key) || isset($seen[$key])
                || !is_string($type) || !in_array($type, $types, true)
                || !is_string($label) || !preg_match('/^[a-z0-9_.-]{1,100}$/', $label)
                || !is_string($hint) || ($hint !== '' && !preg_match('/^[a-z0-9_.-]{1,100}$/', $hint))) {
                return null;
            }

            $definition = ['key' => $key, 'type' => $type, 'label' => $label, 'hint' => $hint];
            $default = $item['default'] ?? ($type === 'checkbox' ? false : '');

            if ($type === 'select') {
                $options = $item['options'] ?? null;

                if (!is_array($options) || array_is_list($options) || count($options) < 1 || count($options) > 30) {
                    return null;
                }

                foreach ($options as $value => $optionLabel) {
                    if (!is_string($value) || strlen($value) > 80 || !is_string($optionLabel) || !preg_match('/^[a-z0-9_.-]{1,100}$/', $optionLabel)) {
                        return null;
                    }
                }

                $definition['options'] = $options;
            }

            if (isset($item['min']) && (!is_numeric($item['min']) || !is_finite((float) $item['min']))
                || isset($item['max']) && (!is_numeric($item['max']) || !is_finite((float) $item['max']))) {
                return null;
            }

            if ($type === 'number') {
                $definition['min'] = isset($item['min']) ? (float) $item['min'] : -1000000;
                $definition['max'] = isset($item['max']) ? (float) $item['max'] : 1000000;

                if ($definition['min'] > $definition['max']) {
                    return null;
                }
            }

            $definition['default'] = $this->validateValue($default, $definition);

            if ($definition['default'] === null) {
                return null;
            }

            $seen[$key] = true;
            $result[] = $definition;
        }

        return $result;
    }

    private function validateValue(mixed $value, array $definition): mixed
    {
        return match ($definition['type']) {
            'checkbox' => in_array($value, [true, 1, '1', 'on'], true) ? true : (in_array($value, [false, 0, '0', null, ''], true) ? false : null),
            'color' => is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/', $value) ? strtolower($value) : null,
            'number' => is_numeric($value) && is_finite((float) $value) && (float) $value >= $definition['min'] && (float) $value <= $definition['max'] ? (string) (float) $value : null,
            'url' => is_string($value) && strlen($value) <= 2048 && ($value === '' || filter_var($value, FILTER_VALIDATE_URL) !== false && in_array(strtolower((string) parse_url($value, PHP_URL_SCHEME)), ['https', 'http'], true)) ? $value : null,
            'select' => is_string($value) && array_key_exists($value, $definition['options']) ? $value : null,
            'text', 'textarea' => $this->text($value, $definition['type'] === 'textarea' ? 5000 : 500),
            default => null,
        };
    }

    private function wouldCycle(string $slug, string $parent): bool
    {
        $seen = [$slug => true];

        while ($parent !== null) {
            if (isset($seen[$parent])) {
                return true;
            }

            $seen[$parent] = true;
            $theme = $this->find($parent);
            $parent = $theme['parent'] ?? null;
        }

        return false;
    }

    private function text(mixed $value, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return mb_strlen($value) <= $max && !preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $value) ? $value : null;
    }

    private function writeManifest(string $dir, array $data): bool
    {
        try {
            $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            $tmp = $dir . DIRECTORY_SEPARATOR . '.theme-' . bin2hex(random_bytes(8)) . '.tmp';

            if (file_put_contents($tmp, $json, LOCK_EX) === false) {
                return false;
            }

            @chmod($tmp, 0640);
            $target = $dir . DIRECTORY_SEPARATOR . 'theme.json';
            $backup = $dir . DIRECTORY_SEPARATOR . '.theme-backup-' . bin2hex(random_bytes(8)) . '.tmp';

            if (!@rename($target, $backup)) {
                @unlink($tmp);

                return false;
            }

            if (@rename($tmp, $target)) {
                @unlink($backup);

                return true;
            }

            @rename($backup, $target);
            @unlink($tmp);

            return false;
        } catch (\Throwable $e) {
            error_log('Theme manifest could not be saved: ' . $e->getMessage());

            return false;
        }
    }

    private function removeTree(string $path): void
    {
        if (is_link($path)) {
            @unlink($path);
            @rmdir($path);

            return;
        }

        if (!is_dir($path)) {
            is_file($path) && @unlink($path);

            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->removeTree($path . DIRECTORY_SEPARATOR . $entry);
            }
        }

        @rmdir($path);
    }
}
