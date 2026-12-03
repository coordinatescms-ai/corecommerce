<?php

// Cron task "delivery_sync". Started by cron_manager.php; can be run by hand: php scripts/cron/delivery_sync.php
$app = require dirname(__DIR__, 2) . '/bootstrap/cron.php';

exit(\App\Cron\ScriptRunner::run($app, 'delivery_sync'));
