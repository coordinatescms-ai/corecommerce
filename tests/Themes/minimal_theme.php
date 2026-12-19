<?php

declare(strict_types=1);

// The bundled "Minimal" theme: manifest, settings validation, translations of its settings, home page blocks and template syntax.
// Usage: php tests/Themes/minimal_theme.php [tree]
$tree = rtrim((string) (realpath((string) ($argv[1] ?? dirname(__DIR__, 2))) ?: ''), '/');
require $tree . '/vendor/autoload.php';

use App\Services\SettingsService;
use App\Themes\ThemeCatalog;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\Source;

$fail = 0;
$check = function (string $name, mixed $expected, mixed $actual) use (&$fail): void {
    if ($expected !== $actual) {
        $fail++;
        echo "FAIL $name: expected " . json_encode($expected, JSON_UNESCAPED_UNICODE) . ' got ' . json_encode($actual, JSON_UNESCAPED_UNICODE) . "\n";
    }
};

$store = new class extends SettingsService {
    /** @var array<string,string> */
    public array $data = [];

    public function get(string $key, ?string $default = null): ?string
    {
        return $this->data[$key] ?? $default;
    }

    public function all(): array
    {
        return $this->data;
    }

    public function setMany(array $values): void
    {
        foreach ($values as $k => $v) {
            $this->data[$k] = (string) $v;
        }
    }
};
$catalog = new ThemeCatalog($tree . '/themes', $store);

$theme = $catalog->find('minimal');
$check('manifest is valid', true, $theme !== null);
if ($theme === null) {
    echo "FAILED: manifest of the minimal theme is rejected\n";
    exit(1);
}
$check('child of default', 'default', $theme['parent'] ?? null);
$check('settings count within the limit', true, count($theme['settings']) <= 30);

// Every label, hint and option has a translation in all three bundled languages.
foreach (['en', 'uk', 'de'] as $lang) {
    $messages = require $tree . '/src/lang/' . $lang . '/messages.php';
    foreach ($theme['settings'] as $s) {
        $keys = [$s['label'], ...(($s['hint'] ?? '') !== '' ? [$s['hint']] : []), ...array_values($s['options'] ?? [])];
        foreach ($keys as $key) {
            $check("translation $lang:$key", true, isset($messages[$key]) && $messages[$key] !== '');
        }
    }
}

// Every value a home slot can take has a template, and every slot offers the same list.
$slotOptions = null;
foreach ($theme['settings'] as $s) {
    if (str_starts_with($s['key'], 'home_block_')) {
        $slotOptions ??= array_keys($s['options']);
        $check('same options in ' . $s['key'], $slotOptions, array_keys($s['options']));
        $check('default of ' . $s['key'] . ' is an option', true, in_array($s['default'], $s['options'] === [] ? [] : array_keys($s['options']), true));
    }
}
foreach ($slotOptions ?? [] as $option) {
    if ($option !== 'none') {
        $check("home/$option.twig exists", true, is_file($tree . "/themes/minimal/views/home/$option.twig"));
    }
}
$defaults = array_column(array_filter($theme['settings'], static fn ($s) => str_starts_with($s['key'], 'home_block_')), 'default');
$check('default slots show each block once', count($defaults), count(array_unique($defaults)));

// Saving: good values are stored, bad ones are refused (nothing unsafe reaches the CSS).
$good = [];
foreach ($theme['settings'] as $s) {
    $good[$s['key']] = $s['type'] === 'checkbox' ? ($s['default'] ? '1' : '0') : (string) $s['default'];
}
$check('defaults save', ['ok' => true], $catalog->saveOptions('minimal', $good));
$bad = [
    'primary_color' => 'red', 'page_background' => 'url(x)', 'columns_desktop' => '9', 'columns_mobile' => '0',
    'home_block_1' => '../layout', 'header_bg_image' => 'javascript:alert(1)', 'card_radius' => '99', 'header_bg_overlay' => '120',
    'content_width' => '100',
];
foreach ($bad as $key => $value) {
    $result = $catalog->saveOptions('minimal', [$key => $value] + $good);
    $check("bad $key refused", false, $result['ok']);
}
$check('good image address saves', ['ok' => true], $catalog->saveOptions('minimal', ['header_bg_image' => 'https://shop.example/uploads/h.jpg'] + $good));
$check('stored image address read back', 'https://shop.example/uploads/h.jpg', $catalog->find('minimal')['values']['header_bg_image'] ?? null);

// All templates of the theme compile (syntax).
$twig = new Environment(new FilesystemLoader($tree . '/themes/minimal/views'));
foreach (['asset_url', 'csp_nonce', 'slot'] as $name) {
    $twig->addFunction(new \Twig\TwigFunction($name, static fn () => ''));
}
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tree . '/themes/minimal/views', FilesystemIterator::SKIP_DOTS));
$count = 0;
foreach ($iterator as $file) {
    if ($file->getExtension() === 'twig') {
        $count++;
        try {
            $twig->parse($twig->tokenize(new Source((string) file_get_contents($file->getPathname()), $file->getFilename())));
        } catch (Throwable $e) {
            $fail++;
            echo 'FAIL syntax ' . $file->getFilename() . ': ' . $e->getMessage() . "\n";
        }
    }
}
$check('templates found', true, $count >= 15);

echo $fail === 0 ? "OK minimal theme\n" : "FAILED: $fail\n";
exit($fail === 0 ? 0 : 1);
