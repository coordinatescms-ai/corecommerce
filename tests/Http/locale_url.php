<?php

declare(strict_types=1);

/**
 * Language addresses (/de/...): which address belongs to which language and how a finished page is rewritten.
 *   php tests/Http/locale_url.php
 */

$tree = dirname(__DIR__, 2);
require_once $tree . '/src/Http/LocaleUrl.php';
require_once $tree . '/src/Http/LocalePageRewriter.php';

use App\Http\LocalePageRewriter;
use App\Http\LocaleUrl;

$failed = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . ($ok || $detail === '' ? '' : '  (' . $detail . ')') . "\n";
    $failed += $ok ? 0 : 1;
};

$urls = new LocaleUrl('uk', ['uk', 'en', 'de']);

$check('split: code and rest', $urls->split('/de/products/x?page=2') === ['de', '/products/x?page=2']);
$check('split: home', $urls->split('/en') === ['en', '/'] && $urls->split('/en/') === ['en', '/'] && $urls->split('/en?x=1') === ['en', '/?x=1']);
$check('split: the main language is recognised', $urls->split('/uk/cart') === ['uk', '/cart']);
$check('split: other words are not codes', $urls->split('/design') === [null, '/design'] && $urls->split('/fr/x') === [null, '/fr/x']);
$check('add: pages', $urls->add('/products/x?a=1#b', 'de') === '/de/products/x?a=1#b' && $urls->add('/', 'de') === '/de' && $urls->add('/?q=1', 'en') === '/en?q=1');
$check('add: the main and unknown languages have no code', $urls->add('/cart', 'uk') === '/cart' && $urls->add('/cart', 'fr') === '/cart' && $urls->add('/cart', null) === '/cart');
$check('add: not twice', $urls->add('/de/cart', 'en') === '/de/cart');
foreach (['/admin', '/admin/orders', '/assets/css/a.css', '/uploads/x.webp', '/locale/en', '/auth/google/callback', '/payment/return/abc', '/sitemap.xml', '/feeds/google.xml', '//evil.example', 'https://example.com/x', '#top', '?page=2'] as $url) {
    $check('add: unchanged ' . $url, $urls->add($url, 'de') === $url);
}
$off = new LocaleUrl('uk', ['uk', 'en'], false);
$check('no choice for visitors, no language addresses', $off->languages() === [] && $off->add('/cart', 'en') === '/cart');

$site = 'https://shop.example';
$page = '<!doctype html><html><head><link rel="canonical" href="' . $site . '/products/x">'
    . '<script type="application/ld+json">{"url":"https:\/\/shop.example\/products\/x","image":"https:\/\/shop.example\/uploads\/p.webp"}</script></head>'
    . '<body><a class="a" href="/cart">c</a><a href="/admin">a</a><a href="/locale/en?return=/cart">en</a><form method="post" action="/cart/add/1"></form>'
    . '<a href="https://other.example/">o</a><img src="/uploads/p.webp"></body></html>';
$out = (new LocalePageRewriter($urls))->rewrite($page, 'de', $site);
$check('page: links and forms', str_contains($out, 'href="/de/cart"') && str_contains($out, 'action="/de/cart/add/1"'), $out);
$check('page: admin, switcher, files and other sites stay', str_contains($out, 'href="/admin"') && str_contains($out, 'href="/locale/en?return=/cart"') && str_contains($out, 'src="/uploads/p.webp"') && str_contains($out, 'href="https://other.example/"'));
$check('page: canonical', str_contains($out, 'rel="canonical" href="' . $site . '/de/products/x"'));
$check('page: structured data', str_contains($out, 'shop.example\/de\/products\/x') && str_contains($out, 'shop.example\/uploads\/p.webp'), $out);
$check('page: hreflang', str_contains($out, 'hreflang="uk" href="' . $site . '/products/x"') && str_contains($out, 'hreflang="de" href="' . $site . '/de/products/x"') && str_contains($out, 'hreflang="en" href="' . $site . '/en/products/x"') && str_contains($out, 'hreflang="x-default" href="' . $site . '/products/x"'));
$main = (new LocalePageRewriter($urls))->rewrite($page, 'uk', $site);
$check('page: the main language only gets hreflang', str_contains($main, 'href="/cart"') && str_contains($main, 'hreflang="de"'));
$hidden = (new LocalePageRewriter($urls))->rewrite(str_replace('<head>', '<head><meta name="robots" content="noindex">', $page), 'de', $site);
$check('page: no hreflang on a page closed to indexing', !str_contains($hidden, 'hreflang'));

echo $failed === 0 ? "\nAll checks passed.\n" : "\n{$failed} checks failed.\n";
exit($failed === 0 ? 0 : 1);
