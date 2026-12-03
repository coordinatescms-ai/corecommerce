<?php

// Cron task "queue_work". Started by cron_manager.php; can be run by hand: php scripts/cron/queue_work.php
$app = require dirname(__DIR__, 2) . '/bootstrap/cron.php';

exit(\App\Cron\ScriptRunner::run($app, 'queue_work'));
