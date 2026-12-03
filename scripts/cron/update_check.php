<?php

// Cron task "update_check". Started by cron_manager.php; can be run by hand: php scripts/cron/update_check.php
$app = require dirname(__DIR__, 2) . '/bootstrap/cron.php';

exit(\App\Cron\ScriptRunner::run($app, 'update_check'));
