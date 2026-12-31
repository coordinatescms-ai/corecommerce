<?php

declare(strict_types=1);

/**
 * The photo stage of the CSV import in cron, on the database of .env: hand-over, the job in slices, the new upload beside it,
 * cancel, and the fallback without cron. Makes its own rows (SKU prefix BGTEST-) and removes them.
 *   php tests/Import/photo_background.php
 */

$app = require dirname(__DIR__, 2) . '/bootstrap/cron.php';

use App\Cron\CronManager;
use App\Import\ImportImageDownloader;
use App\Import\ImportImages;
use App\Import\ImportPhotoJob;
use App\Import\ImportPhotoQueue;
use App\Import\ProductImportService;
use App\Import\ProductRowImporter;
use App\Support\Queue\DatabaseQueue;
use CoreCommerce\Core\Database\Connection;

$failed = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . ($ok || $detail === '' ? '' : '  (' . $detail . ')') . "\n";
    $failed += $ok ? 0 : 1;
};

$pdo = Connection::getInstance();
$savedTick = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = '" . CronManager::HEARTBEAT_KEY . "'")->fetchColumn();
$savedTask = $pdo->query("SELECT is_enabled, schedule FROM cron_tasks WHERE code = 'queue_work'")->fetch(PDO::FETCH_ASSOC);
$tick = static function (?int $ago) use ($pdo): void {
    $pdo->prepare('DELETE FROM settings WHERE setting_key = ?')->execute([CronManager::HEARTBEAT_KEY]);

    if ($ago !== null) {
        $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)')->execute([CronManager::HEARTBEAT_KEY, gmdate('Y-m-d H:i:s', time() - $ago)]);
    }
};
$cleanup = static function () use ($pdo): void {
    foreach ($pdo->query("SELECT DISTINCT product_id FROM product_variants WHERE sku LIKE 'BGTEST-%'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        foreach ($pdo->query('SELECT filename FROM product_images WHERE product_id = ' . (int) $id)->fetchAll(PDO::FETCH_COLUMN) as $name) {
            foreach (['original', 'medium', 'thumb'] as $folder) {
                @unlink(PUBLIC_PATH . '/uploads/products/' . $folder . '/' . $name . '.webp');
            }
        }

        $pdo->exec('DELETE FROM stock_movements WHERE variant_id IN (SELECT id FROM product_variants WHERE product_id = ' . (int) $id . ')');
        $pdo->exec('DELETE FROM products WHERE id = ' . (int) $id);
    }

    $pdo->exec("DELETE FROM brands WHERE name LIKE 'BGTEST%'");
    $pdo->exec('DELETE FROM product_imports');
    $pdo->exec("DELETE FROM jobs WHERE queue = 'background'");
};
$cleanup();

$png = tempnam(sys_get_temp_dir(), 'bgpng');
$im = imagecreatetruecolor(40, 30);
imagepng($im, $png);
imagedestroy($im);
$images = $app->make(ImportImages::class);
$images->useDownloader(new ImportImageDownloader(function (string $url) use ($png): array {
    if (str_contains($url, 'missing')) {
        return ['path' => null, 'error' => 'import_image_not_found'];
    }

    $copy = tempnam(sys_get_temp_dir(), 'bgcopy');
    copy($png, $copy);

    return ['path' => $copy, 'error' => null];
}));

$queue = $app->make(ImportPhotoQueue::class);
$dir = sys_get_temp_dir() . '/bgtest_' . bin2hex(random_bytes(4));
$service = new ProductImportService($app->make(ProductRowImporter::class), $images, $dir, $queue);
$path = tempnam(sys_get_temp_dir(), 'bgcsv');

$jobs = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM jobs WHERE queue = 'background' AND failed_at IS NULL")->fetchColumn();
$drain = static function (int $id) use ($service): array {
    do {
        $s = $service->step($id);
    } while ($s['active'] && !$s['background']);

    return $s;
};
$upload = static function (string $csv) use ($service, $path, $drain): int {
    file_put_contents($path, $csv);
    $res = $service->create($path, 'bg.csv', null, null);

    if (!$res['ok']) {
        return 0;
    }

    $id = (int) $res['import']['id'];
    $drain($id);
    $service->start($id);

    return $id;
};
$csv = static function (string $sku, int $photos, string $extra = ''): string {
    $urls = [];

    for ($i = 1; $i <= $photos; $i++) {
        $urls[] = "https://img.example/{$sku}-{$i}.png";
    }

    return "sku;name;price;brand;images\nBGTEST-{$sku};Photo {$sku};10;BGTEST Brand;" . implode('|', $urls) . $extra . "\n";
};

// ---- when is cron considered working
$pdo->exec("UPDATE cron_tasks SET is_enabled = 1, schedule = '* * * * *' WHERE code = 'queue_work'");
$tick(null);
$check('never ran: not available', !$queue->available());
$tick(3600);
$check('silent for an hour: not available', !$queue->available());
$tick(20);
$check('ran 20 seconds ago: available', $queue->available());
$pdo->exec("UPDATE cron_tasks SET is_enabled = 0 WHERE code = 'queue_work'");
$check('queue task switched off: not available', !$queue->available());
$pdo->exec("UPDATE cron_tasks SET is_enabled = 1, schedule = '0 3 * * *' WHERE code = 'queue_work'");
$check('queue task once a day: not available', (int) date('G') === 2 || !$queue->available());
$pdo->exec("UPDATE cron_tasks SET schedule = '* * * * *' WHERE code = 'queue_work'");

// ---- hand-over and the job
$tick(20);
$id = $upload($csv('A', 3, '|https://img.example/missing.png'));
$state = $drain($id);
$check('after the rows the photos are handed to cron', $state['background'] === true && $state['phase'] === 'images' && $state['photos']['pending'] === 4 && $jobs() === 1, json_encode($state));
$check('such an import is not in the upload panel', $service->open() === null);
$list = $service->background();
$check('it is in the background list, still one job', count($list) === 1 && $list[0]['id'] === $id && $jobs() === 1);
$pdo->exec("DELETE FROM jobs WHERE queue = 'background'");
$service->background();
$check('a lost job is queued again', $jobs() === 1);

// a zero-length slice handles one step and queues the next one
(new ImportPhotoJob($service, $queue, 0.0))->handle(['import_id' => $id]);
$state = $service->status($id);
$check('the job loads the photos', $state['status'] === 'done' && $state['photos']['done'] === 3 && $state['photos']['failed'] === 1, json_encode($state));
$check('the failed photo is listed', array_column($service->issues($id, 0, 30, 'images'), 'code') === ['import_image_not_found']);
$list = $service->background();
$check('the finished import stays in the list for the person', count($list) === 1 && !$list[0]['active']);

// ---- a new file while photos of the previous one wait; the real worker
$pdo->exec("DELETE FROM jobs WHERE queue = 'background'");
$first = $upload($csv('B', 2));
$drain($first);
$second = $upload($csv('C', 2));
$check('a new upload is allowed beside a background one', $second > 0);
$drain($second);
$check('the first one was not dropped', $service->status($first)['active'] === true && $service->status($second)['active'] === true && $jobs() === 2);
$pdo->exec("DELETE FROM jobs WHERE queue <> 'background'");
$default = $app->make(App\Support\Queue\Worker::class)->work(5);
$check('the default queue (also run by web requests) does not take photo jobs', $default['done'] === 0 && $jobs() === 2);

// ---- cancel
$check('cancel', $service->discard($second));
(new ImportPhotoJob($service, $queue, 0.0))->handle(['import_id' => $second]);
$check('a cancelled import is not loaded and not revived', $service->status($second)['status'] === 'cancelled' && $service->status($second)['photos']['pending'] === 2);

// ---- cron stops: the page takes over
$tick(3600);
$open = $service->open();
$check('cron stopped: the import returns to the panel', $open !== null && $open['id'] === $first && $open['background'] === false && $open['active'] === true, json_encode($open));
$check('and a new upload does not throw it away', $upload($csv('D', 1)) === 0 || $service->status($first)['active'] === true);
$state = $service->step($first);
$check('the page can finish it', $state['status'] === 'done' && $state['photos']['done'] === 2, json_encode($state));

// ---- without cron from the start
$pdo->exec('DELETE FROM product_imports');
$pdo->exec("DELETE FROM jobs WHERE queue = 'background'");
$id = $upload($csv('E', 2));
$state = $drain($id);
$check('no cron: nothing is queued, the page loads the photos', $state['status'] === 'done' && $state['photos']['done'] === 2 && $jobs() === 0 && $state['queued'] === false, json_encode($state));

$cleanup();
$tick(null);

if ($savedTick !== false) {
    $pdo->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)')->execute([CronManager::HEARTBEAT_KEY, $savedTick]);
}

if ($savedTask) {
    $pdo->prepare("UPDATE cron_tasks SET is_enabled = ?, schedule = ? WHERE code = 'queue_work'")->execute([$savedTask['is_enabled'], $savedTask['schedule']]);
}

@unlink($png);
@unlink($path);
array_map('unlink', glob($dir . '/{*,.[!.]*}', GLOB_BRACE) ?: []);
@rmdir($dir);

echo $failed === 0 ? "OK\n" : "FAILED: {$failed}\n";
exit($failed === 0 ? 0 : 1);
