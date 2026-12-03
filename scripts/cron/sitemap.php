<?php

// Cron task "sitemap". Started by cron_manager.php; can be run by hand: php scripts/cron/sitemap.php
$app = require dirname(__DIR__, 2) . '/bootstrap/cron.php';

exit(\App\Cron\ScriptRunner::run($app, 'sitemap'));
