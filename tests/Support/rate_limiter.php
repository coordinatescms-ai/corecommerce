<?php

declare(strict_types=1);

// php tests/Support/rate_limiter.php : the shared limiter (no database needed).
// With an argument (path to the previous project tree) it also proves the new limiter counts exactly like the five old ones.
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use App\Support\Cache\ArrayCache;
use App\Support\RateLimit\RateLimiter;

$fail = 0;
$check = function (string $name, bool $ok) use (&$fail): void {
    $fail += $ok ? 0 : 1;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
};

$now = 1_000_000_000;
$cache = new ArrayCache();
$rl = new RateLimiter($cache, function () use (&$now): int { return $now; });

$r = [];
for ($i = 0; $i < 5; $i++) { $r[] = $rl->hit('t:a', '1.2.3.4', 3, 600); }
$check('hit: 3 allowed, then refused', $r === [true, true, true, false, false]);
$check('another visitor has its own counter', $rl->hit('t:a', '5.6.7.8', 3, 600));
$check('another scope has its own counter', $rl->hit('t:b', '1.2.3.4', 3, 600));
$now += 600;
$check('new window starts from zero', $rl->hit('t:a', '1.2.3.4', 3, 600));

$check('blocked: false at start', !$rl->blocked('p:x', 'v', 2, 60));
$rl->fail('p:x', 'v', 60);
$check('blocked: false after 1 failure', !$rl->blocked('p:x', 'v', 2, 60));
$rl->fail('p:x', 'v', 60);
$check('blocked: true after 2 failures', $rl->blocked('p:x', 'v', 2, 60));
$check('blocked does not count', $rl->blocked('p:x', 'v', 2, 60) && !$rl->blocked('p:x', 'v', 3, 60));

$spy = new class extends ArrayCache {
    public array $seen = [];
    public function set(string $key, mixed $value, int $ttlSeconds): void { $this->seen[] = [$key, $ttlSeconds]; parent::set($key, $value, $ttlSeconds); }
};
(new RateLimiter($spy, fn(): int => $now))->hit('lc:poll', '9.9.9.9', 10, 600);
$keys = $spy->seen;
$check('the address itself is never in the key', !str_contains($keys[0][0], '9.9.9.9'));
$check('key format = old one (scope:sha256:window), ttl = window + 30', $keys[0] === ['lc:poll:' . hash('sha256', '9.9.9.9') . ':' . intdiv($now, 600), 630]);

// Optional: the same numbers as the old classes (needs the previous tree).
if (isset($argv[1])) {
    $old = rtrim($argv[1], '/');
    eval('namespace Old\\LiveChat { ' . preg_replace('/^<\?php\s*|namespace [^;]+;/m', '', file_get_contents($old . '/plugins/live-chat/src/Support/Limiter.php')) . ' }');
    eval('namespace Old\\Promo { ' . preg_replace('/^<\?php\s*|namespace [^;]+;/m', '', file_get_contents($old . '/plugins/promo-codes/src/Support/Limiter.php')) . ' }');
    eval('namespace Old\\Feat { ' . preg_replace('/^<\?php\s*|namespace [^;]+;/m', '', file_get_contents($old . '/plugins/featured-blocks/src/Support/Throttle.php')) . ' }');
    eval('namespace Old\\Search { ' . preg_replace('/^<\?php\s*|namespace [^;]+;/m', '', file_get_contents($old . '/src/Search/RateLimiter.php')) . ' }');

    $a = new ArrayCache(); $b = new ArrayCache();
    $oldLc = new \Old\LiveChat\Limiter($a); $newRl = new RateLimiter($b);
    $same = true;
    for ($i = 0; $i < 25; $i++) { $same = $same && $oldLc->hit('msg', 'v', 20, 60) === $newRl->hit('lc:msg', 'v', 20, 60); }
    $check('live chat: 25 tries give the same answers as the old Limiter', $same);

    $a = new ArrayCache(); $b = new ArrayCache();
    $oldP = new \Old\Promo\Limiter($a); $newRl = new RateLimiter($b); $same = true;
    for ($i = 0; $i < 8; $i++) { $same = $same && $oldP->blocked('v', 5, 60) === $newRl->blocked('promo:apply', 'v', 5, 60); $oldP->fail('v', 60); $newRl->fail('promo:apply', 'v', 60); }
    $check('promo codes: failures block at the same moment', $same);

    $a = new ArrayCache(); $b = new ArrayCache();
    $oldF = new \Old\Feat\Throttle($a); $newRl = new RateLimiter($b); $same = true;
    for ($i = 0; $i < 15; $i++) { $same = $same && $oldF->hit('view', 'v', 10) === $newRl->hit('fx:view', 'v', 10, 60); }
    $check('featured blocks: same answers as the old Throttle', $same);

    $a = new ArrayCache(); $b = new ArrayCache();
    $oldS = new \Old\Search\RateLimiter($a, 5); $newRl = new RateLimiter($b); $same = true;
    for ($i = 0; $i < 9; $i++) { $same = $same && $oldS->hit('v') === $newRl->hit('search:rl', 'v', 5, 60); }
    $check('search: same answers as the old RateLimiter', $same);
}

echo $fail === 0 ? "\nAll passed\n" : "\n$fail failed\n";
exit($fail === 0 ? 0 : 1);
