<?php

/**
 * The only file the operating system has to start, every minute:
 *   Linux:   * * * * * php /path/to/project/cron_manager.php
 *   Windows: Task Scheduler, every 1 minute: php.exe C:\path\to\project\cron_manager.php
 * It reads the table cron_tasks and runs the tasks that are due. The schedule of every task is set in Admin → System → Cron tasks.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

set_time_limit(0);
ignore_user_abort(true);

$app = require __DIR__ . '/bootstrap/cron.php';

try {
    $result = $app->make(\App\Cron\CronManager::class)->run();
} catch (\Throwable $e) {
    fwrite(STDERR, 'cron_manager failed: ' . $e->getMessage() . PHP_EOL);
    error_log('cron_manager failed: ' . $e->getMessage());
    exit(1);
}

if ($result['locked']) {
    echo "The previous cron_manager is still working.\n";
    exit(0);
}

echo sprintf("started: %d, ok: %d, failed: %d, skipped: %d, interrupted: %d\n", $result['started'], $result['ok'], $result['failed'], $result['skipped'], $result['interrupted']);
exit(0);
