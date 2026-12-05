<?php

declare(strict_types=1);

// A paid plugin cannot be updated to a version released after the year of updates; a free plugin is not affected. No database.
// Usage: php tests/Licensing/plugin_updates.php [tree]
$tree = rtrim((string) (realpath((string) ($argv[1] ?? dirname(__DIR__, 2))) ?: ''), '/');
require $tree . '/vendor/autoload.php';

use App\Licensing\LicenseHttp;
use App\Licensing\LicenseKeys;
use App\Licensing\LicenseService;
use App\Plugins\PluginCatalog;
use App\Plugins\PluginInstaller;
use App\Plugins\PluginRepository;
use App\Services\SettingsService;

$fail = 0;
$check = function (string $name, mixed $expected, mixed $actual) use (&$fail): void {
    if ($expected !== $actual) {
        $fail++;
        echo "FAIL $name: expected " . json_encode($expected) . ' got ' . json_encode($actual) . "\n";
    }
};

$root = sys_get_temp_dir() . '/cc_lic_' . bin2hex(random_bytes(4));
mkdir($root . '/plugins', 0777, true);
mkdir($root . '/tmp', 0777, true);

$repo = new class () extends PluginRepository {
    public function states(): array
    {
        return [];
    }
};
$store = new class () extends SettingsService {
    public array $data = [];

    public function __construct()
    {
    }

    public function get(string $key, ?string $default = null): ?string
    {
        return $this->data[$key] ?? $default;
    }

    public function setMany(array $values): void
    {
        $this->data = array_merge($this->data, $values);
    }
};

$pair = sodium_crypto_sign_keypair();
$b64 = fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$json = json_encode(['v' => 1, 'product' => 'paidone', 'domain' => 'shop.example.com', 'key' => str_repeat('b', 16), 'issued_at' => '2026-12-04', 'updates_until' => '2027-12-04']);
$store->data['license.paidone.token'] = 'cc1.' . $b64($json) . '.' . $b64(sodium_crypto_sign_detached(\App\Licensing\LicenseToken::PREFIX . $json, sodium_crypto_sign_secretkey($pair)));
$licenses = new LicenseService($store, new LicenseKeys([base64_encode(sodium_crypto_sign_publickey($pair))]), new LicenseHttp(), 'shop.example.com', 'https://example.test/api', fn () => '2027-06-01');

$catalog = new PluginCatalog($root . '/plugins', $repo);
$installer = new PluginInstaller($catalog, $root . '/tmp', $licenses);

$zip = function (string $slug, string $version, array $extra) use ($root): string {
    $path = $root . '/' . $slug . '-' . $version . '.zip';
    $z = new ZipArchive();
    $z->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('plugin.json', json_encode(['slug' => $slug, 'name' => $slug, 'version' => $version, 'type' => 'other'] + $extra));
    $z->addFromString('plugin.php', "<?php\nreturn 'X';\n");
    $z->close();

    return $path;
};

// paid plugin: install (no license needed to put the files in place), then updates
$r = $installer->install($zip('paidone', '1.0.0', ['paid' => true, 'released_at' => '2026-12-04']));
$check('a paid plugin can be installed (it is enabled only with a license)', true, $r['ok']);
$r = $installer->install($zip('paidone', '1.1.0', ['paid' => true, 'released_at' => '2027-03-01']));
$check('an update released inside the year', true, $r['ok'] && $r['updated']);
$r = $installer->install($zip('paidone', '1.2.0', ['paid' => true, 'released_at' => '2028-01-15']));
$check('an update released after the year is refused', 'error_plugin_license_updates_ended', $r['error']);
$check('the refused update is not installed', '1.1.0', json_decode((string) file_get_contents($root . '/plugins/paidone/plugin.json'), true)['version']);

// a paid plugin without any license: no update at all
$r = $installer->install($zip('paidtwo', '1.0.0', ['paid' => true, 'released_at' => '2026-12-04']));
$r = $installer->install($zip('paidtwo', '1.1.0', ['paid' => true, 'released_at' => '2026-12-05']));
$check('no license: no update', 'error_plugin_license_updates_ended', $r['error']);

// a free plugin is never blocked
$installer->install($zip('freeone', '1.0.0', []));
$r = $installer->install($zip('freeone', '1.1.0', []));
$check('free plugin update', true, $r['ok'] && $r['updated']);

// cleanup
$rm = function (string $d) use (&$rm): void {
    foreach (scandir($d) ?: [] as $f) {
        if ($f !== '.' && $f !== '..') {
            is_dir("$d/$f") ? $rm("$d/$f") : unlink("$d/$f");
        }
    }
    rmdir($d);
};
$rm($root);

echo $fail === 0 ? "OK\n" : "$fail failed\n";
exit($fail === 0 ? 0 : 1);
