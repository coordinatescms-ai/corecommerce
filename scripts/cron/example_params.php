<?php

// An example of your own cron script: copy this file in scripts/cron, rename it and put your work instead of the echo.
// Then it appears in System → Cron tasks → "Add task" → "Script file". Run by hand: php scripts/cron/example_params.php
// Parameters of the task (the JSON field of the form) come as an array. Print what the log should show; exit(1) means failure.
$app = require dirname(__DIR__, 2) . '/bootstrap/cron.php';

$params = \App\Cron\ScriptRunner::params();

echo 'Example task finished. Parameters: ' . ($params === [] ? 'none' : json_encode($params, JSON_UNESCAPED_UNICODE)) . "\n";

exit(0);
