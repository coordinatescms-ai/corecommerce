<?php

// Cron task "cart_prune". Started by cron_manager.php; can be run by hand: php scripts/cron/cart_prune.php
$app = require dirname(__DIR__, 2) . '/bootstrap/cron.php';

exit(\App\Cron\ScriptRunner::run($app, 'cart_prune'));
