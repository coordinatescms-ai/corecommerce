<?php

declare(strict_types=1);

// php tests/Http/local_url.php : a Referer / "return to" value may only lead to a page of this site.
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use CoreCommerce\Core\Http\LocalUrl;

$fail = 0;
foreach ([
    ['https://shop.test/cart?a=1&b=2', '/cart?a=1&b=2'],
    ['http://shop.test/admin/orders?page=2#x', '/admin/orders?page=2'],
    ['https://shop.test', '/'],
    ['/relative/path?x=1', '/relative/path?x=1'],
    ['https://evil.example/phish', '/phish'],              // other site: only the path is kept, so we stay here
    ['//evil.example/x', '/x'],                            // read as host evil.example: only the path /x is kept, we stay on this site
    ['///evil.example', '/'],
    ['https://shop.test//evil.example/x', '/'],            // path starting with // would be read as another host
    ['/\\evil.example', '/'],
    ["https://shop.test/a\r\nSet-Cookie: x=1", '/'],
    ["https://shop.test/a\x00b", '/'],
    ['javascript:alert(1)', '/'],                          // no path: nothing to follow
    ['data:text/html,<script>', '/'],
    ['mailto:a@b.c', '/'],
    ['', '/'],
    [null, '/'],
    [['x'], '/'],
    [str_repeat('a', 3000), '/'],
    ['http:///weird', '/'],
] as $i => [$in, $expected]) {
    $got = LocalUrl::fromReferer($in);
    $ok = $got === $expected;
    $fail += $ok ? 0 : 1;
    echo ($ok ? 'ok   ' : 'FAIL ') . '#' . $i . ' ' . substr((string) json_encode($in, JSON_UNESCAPED_SLASHES), 0, 60) . ($ok ? '' : " expected '$expected' got '$got'") . "\n";
}

echo 'ok   own fallback: ' . (LocalUrl::fromReferer(null, '/cart') === '/cart' ? 'yes' : 'NO') . "\n";
echo $fail === 0 ? "\nAll passed\n" : "\n$fail failed\n";
exit($fail === 0 ? 0 : 1);
