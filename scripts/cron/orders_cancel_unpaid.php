<?php

// Cron task "orders_cancel_unpaid". Started by cron_manager.php; can be run by hand: php scripts/cron/orders_cancel_unpaid.php
$app = require dirname(__DIR__, 2) . '/bootstrap/cron.php';

exit(\App\Cron\ScriptRunner::run($app, 'orders_cancel_unpaid'));
