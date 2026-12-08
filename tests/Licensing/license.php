<?php

declare(strict_types=1);

// Licenses of paid plugins: the signed token, the domain, the year of updates, and the rules of the plugin classes. No database, no network.
// Usage: php tests/Licensing/license.php [tree]
$tree = rtrim((string) (realpath((string) ($argv[1] ?? dirname(__DIR__, 2))) ?: ''), '/');
require $tree . '/vendor/autoload.php';

use App\Licensing\LicenseHttp;
use App\Licensing\LicenseKeys;
use App\Licensing\LicenseService;
use App\Licensing\LicenseToken;
use App\Plugins\ManifestReader;
use App\Services\SettingsService;

$fail = 0;
$check = function (string $name, mixed $expected, mixed $actual) use (&$fail): void {
    if ($expected !== $actual) {
        $fail++;
        echo "FAIL $name: expected " . json_encode($expected) . ' got ' . json_encode($actual) . "\n";
    }
};
$b64 = fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$make = function (array $payload, string $secret, string $prefix = LicenseToken::PREFIX) use ($b64): string {
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES);

    return 'cc1.' . $b64($json) . '.' . $b64(sodium_crypto_sign_detached($prefix . $json, $secret));
};
$errorOf = function (callable $f): string {
    try {
        $f();

        return 'no error';
    } catch (\RuntimeException $e) {
        return $e->getMessage();
    }
};

$pair = sodium_crypto_sign_keypair();
$secret = sodium_crypto_sign_secretkey($pair);
$public = sodium_crypto_sign_publickey($pair);
$other = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
$payload = ['v' => 1, 'product' => 'stripe', 'domain' => 'shop.example.com', 'key' => str_repeat('a', 16), 'issued_at' => '2026-12-04', 'updates_until' => '2027-12-04'];

// --- the token
$ok = LicenseToken::verify($make($payload, $secret), [$public]);
$check('valid token: product', 'stripe', $ok['product']);
$check('valid token: updates_until', '2027-12-04', $ok['updates_until']);
$check('signed by another key', 'license_error_bad_token', $errorOf(fn () => LicenseToken::verify($make($payload, $other), [$public])));
$check('no trusted key at all', 'license_error_bad_token', $errorOf(fn () => LicenseToken::verify($make($payload, $secret), [])));
$check('signature of another kind (no prefix)', 'license_error_bad_token', $errorOf(fn () => LicenseToken::verify($make($payload, $secret, ''), [$public])));
$parts = explode('.', $make($payload, $secret));
$tampered = $payload;
$tampered['updates_until'] = '2099-01-01';
$check('payload changed after signing', 'license_error_bad_token', $errorOf(fn () => LicenseToken::verify('cc1.' . $b64(json_encode($tampered)) . '.' . $parts[2], [$public])));
$check('garbage', 'license_error_bad_token', $errorOf(fn () => LicenseToken::verify('not a token', [$public])));
$check('too long', 'license_error_bad_token', $errorOf(fn () => LicenseToken::verify(str_repeat('a', 5000), [$public])));
$bad = $payload;
$bad['product'] = '../x';
$check('bad product in a signed token', 'license_error_bad_token', $errorOf(fn () => LicenseToken::verify($make($bad, $secret), [$public])));
$bad = $payload;
$bad['updates_until'] = '2027-13-45';
$check('bad date in a signed token', 'license_error_bad_token', $errorOf(fn () => LicenseToken::verify($make($bad, $secret), [$public])));

// --- the service, with an in-memory store and a fake server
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
$server = new class () extends LicenseHttp {
    public array $answer = [];
    public array $last = [];
    public bool $down = false;

    public function post(string $url, array $body): array
    {
        $this->last = $body;

        if ($this->down) {
            throw new \RuntimeException('license_error_server_unreachable');
        }

        return $this->answer;
    }
};
$keys = new LicenseKeys([base64_encode($public)]);
$service = fn (string $today = '2026-12-10', string $domain = 'shop.example.com') => new LicenseService($store, $keys, $server, $domain, 'https://example.test/api', fn () => $today);

$check('nothing activated', 'none', $service()->info('stripe')['state']);
$check('nothing activated: may not run', false, $service()->allowsRun('stripe'));

$server->answer = ['ok' => true, 'token' => $make($payload, $secret)];
$r = $service()->activate('stripe', 'WHOP-KEY-1234567');
$check('activation ok', true, $r['ok']);
$check('the server got the key, the product and the domain', ['action' => 'activate', 'product' => 'stripe', 'key' => 'WHOP-KEY-1234567', 'domain' => 'shop.example.com'], $server->last);
$check('the key is not stored', false, str_contains(json_encode($store->data), 'WHOP-KEY-1234567'));
$check('active during the year', 'active', $service()->info('stripe')['state']);
$check('active: may run', true, $service()->allowsRun('stripe'));
$check('a version released in the year', true, $service()->allowsVersionFrom('stripe', '2027-06-01'));
$check('a version released on the last day', true, $service()->allowsVersionFrom('stripe', '2027-12-04'));
$check('a version released later', false, $service()->allowsVersionFrom('stripe', '2027-12-05'));
$check('last day of the term: still active', 'active', $service('2027-12-04')->info('stripe')['state']);
$check('no grace period set: state ended after the year', 'ended', $service('2027-12-05')->info('stripe')['state']);
$check('no grace period set: no grace date', null, $service('2027-12-05')->info('stripe')['grace_until']);
$check('no grace period set: still may run', true, $service('2027-12-05')->allowsRun('stripe'));
$check('no grace period set: may run years later', true, $service('2030-01-01')->allowsRun('stripe'));
$check('grace 14: last day of the term still active', 'active', $service('2027-12-04')->info('stripe', 14)['state']);
$check('grace 14: after the term state grace', 'grace', $service('2027-12-05')->info('stripe', 14)['state']);
$check('grace 14: last day of the grace period', '2027-12-18', $service('2027-12-05')->info('stripe', 14)['grace_until']);
$check('grace 14: still may run', true, $service('2027-12-05')->allowsRun('stripe', 14));
$check('grace 14: last day of grace still runs', true, $service('2027-12-18')->allowsRun('stripe', 14));
$check('grace 14: last day of grace state', 'grace', $service('2027-12-18')->info('stripe', 14)['state']);
$check('grace 14: after grace state stopped', 'stopped', $service('2027-12-19')->info('stripe', 14)['state']);
$check('grace 14: after grace may not run', false, $service('2027-12-19')->allowsRun('stripe', 14));
$check('grace 14: dates are still shown when stopped', '2027-12-04', $service('2027-12-19')->info('stripe', 14)['updates_until']);
$check('grace 14: during the term runs', true, $service('2027-06-01')->allowsRun('stripe', 14));
$check('grace 14: no token, no run', false, $service()->allowsRun('liqpay', 14));
$check('old version allowed after the year', true, $service('2027-12-05')->allowsVersionFrom('stripe', '2027-12-01'));
$check('a version released after the term is not allowed', false, $service('2027-12-05')->allowsVersionFrom('stripe', '2027-12-06'));
$check('the token of another domain is not valid', 'none', $service('2026-12-10', 'other.example.com')->info('stripe')['state']);
$check('the token is for one product only', 'none', $service()->info('liqpay')['state']);
$check('bad date format of a release', false, $service()->allowsVersionFrom('stripe', 'tomorrow'));

$server->answer = ['ok' => false, 'error' => 'domain_mismatch'];
$check('server says domain mismatch', 'license_error_domain_mismatch', $service()->activate('stripe', 'WHOP-KEY-1234567')['error']);
$server->answer = ['ok' => false, 'error' => 'something new'];
$check('unknown server error', 'license_error_server', $service()->activate('stripe', 'WHOP-KEY-1234567')['error']);
$server->answer = ['ok' => true, 'token' => $make($payload, $other)];
$check('a forged token from the server', 'license_error_bad_token', $service()->activate('stripe', 'WHOP-KEY-1234567')['error']);
$wrong = $payload;
$wrong['product'] = 'liqpay';
$server->answer = ['ok' => true, 'token' => $make($wrong, $secret)];
$check('a token for another product', 'license_error_wrong_product', $service()->activate('stripe', 'WHOP-KEY-1234567')['error']);
$server->down = true;
$check('server down', 'license_error_server_unreachable', $service()->activate('stripe', 'WHOP-KEY-1234567')['error']);
$check('key with spaces inside', 'license_error_key_format', $service()->activate('stripe', 'a b c d e f g h')['error']);
$check('empty key', 'license_error_key_format', $service()->activate('stripe', '  ')['error']);
$check('bad slug', 'license_error_key_format', $service()->activate('../x', 'WHOP-KEY-1234567')['error']);

// --- the domain of the shop
$check('domain of a url', 'shop.example.com', LicenseService::domainOf('https://www.Shop.Example.com:8443/path'));
$check('domain without scheme', 'shop.example.com', LicenseService::domainOf('shop.example.com'));

// --- the manifest
$m = fn (array $extra) => ManifestReader::parse(json_encode(['slug' => 'stripe', 'name' => 'Stripe', 'version' => '1.0.0', 'type' => 'payment'] + $extra))['manifest'];
$check('free plugin', false, $m([])['paid']);
$check('paid plugin', true, $m(['paid' => true, 'released_at' => '2026-12-04'])['paid']);
$check('paid plugin needs a release date', null, $m(['paid' => true]));
$check('paid must be a boolean', null, $m(['paid' => 'yes', 'released_at' => '2026-12-04']));
$check('grace days read from the manifest', 14, $m(['paid' => true, 'released_at' => '2026-12-04', 'license_grace_days' => 14])['license_grace_days']);
$check('no grace days by default', null, $m(['paid' => true, 'released_at' => '2026-12-04'])['license_grace_days']);
$check('grace days must be a number', null, $m(['paid' => true, 'released_at' => '2026-12-04', 'license_grace_days' => '14']));
$check('grace days must be positive', null, $m(['paid' => true, 'released_at' => '2026-12-04', 'license_grace_days' => 0]));
$check('grace days only for a paid plugin', null, $m(['license_grace_days' => 14]));
$check('bad release date', null, $m(['paid' => true, 'released_at' => '04.12.2026']));

echo $fail === 0 ? "OK\n" : "$fail failed\n";
exit($fail === 0 ? 0 : 1);
