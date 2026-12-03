<?php

// Runs the cron task whose code is given: php scripts/cron/run_task.php <code>. The script of tasks added by plugins.
$app = require dirname(__DIR__, 2) . '/bootstrap/cron.php';

$code = (string) ($argv[1] ?? '');

if (!preg_match(\App\Cron\CronRegistry::CODE_PATTERN, $code)) {
    fwrite(STDERR, "Usage: php scripts/cron/run_task.php <code>\n");
    exit(1);
}

exit(\App\Cron\ScriptRunner::run($app, $code));
