<?php

declare(strict_types=1);

// php tests/Security/client_ip.php : checks how the visitor address is found (no database needed).
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use App\Security\ClientIp;

$fail = 0;
$check = function (string $name, string $expected, array $server, bool $trust = false, array $proxies = []) use (&$fail): void {
    $got = (new ClientIp($server, $trust, $proxies))->address();
    $ok = $got === $expected;
    $fail += $ok ? 0 : 1;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok ? '' : " (expected '$expected', got '$got')") . "\n";
};

$c = '203.0.113.7';
$check('direct, no proxy trust', $c, ['REMOTE_ADDR' => $c]);
$check('forged header ignored without TRUST_PROXY', '10.0.0.5', ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => $c]);
$check('trusted, but connection is not from a proxy (public): header ignored', $c, ['REMOTE_ADDR' => $c, 'HTTP_X_FORWARDED_FOR' => '1.2.3.4'], true);
$check('local proxy, one hop', $c, ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => $c], true);
$check('local proxy, visitor forged a left value', $c, ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '9.9.9.9, ' . $c], true);
$check('two proxies, ranges', $c, ['REMOTE_ADDR' => '173.245.48.9', 'HTTP_X_FORWARDED_FOR' => $c . ', 10.1.1.1'], true, ['173.245.48.0/20', '10.0.0.0/8']);
$check('connection not in the trusted list: header ignored', '198.51.100.9', ['REMOTE_ADDR' => '198.51.100.9', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4'], true, ['173.245.48.0/20']);
$check('star = trust the connection', $c, ['REMOTE_ADDR' => '198.51.100.9', 'HTTP_X_FORWARDED_FOR' => $c], true, ['*']);
$check('garbage right of chain: fall back to proxy address', '10.0.0.5', ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4, <script>'], true);
$check('IPv6 visitor', '2001:db8::1', ['REMOTE_ADDR' => '::1', 'HTTP_X_FORWARDED_FOR' => '2001:db8::1'], true);
$check('IPv6 range', '2001:db8::1', ['REMOTE_ADDR' => 'fd00::2', 'HTTP_X_FORWARDED_FOR' => '2001:db8::1'], true, ['fd00::/8']);
$check('no REMOTE_ADDR (CLI)', '', []);
$check('invalid REMOTE_ADDR', '', ['REMOTE_ADDR' => 'abc']);
$check('X-Real-IP when no X-Forwarded-For', $c, ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_REAL_IP' => $c], true);
$check('all trusted chain: leftmost', '10.2.2.2', ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '10.2.2.2, 10.3.3.3'], true);

echo $fail === 0 ? "\nAll passed\n" : "\n$fail failed\n";
exit($fail === 0 ? 0 : 1);
