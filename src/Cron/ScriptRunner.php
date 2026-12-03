<?php

namespace App\Cron;

use CoreCommerce\Core\Application;

/**
 * What every script in scripts/cron does after bootstrap/cron.php: run one task and report. Exit code 0 = success.
 * A script can also be started by hand (php scripts/cron/queue_work.php) to try a task without the manager.
 */
final class ScriptRunner
{
    /** @return array<string,mixed> the parameters (JSON) of the task that is running now; empty when there are none */
    public static function params(): array
    {
        $raw = getenv('CRON_PARAMS');

        return CronParams::decode(is_string($raw) ? $raw : null);
    }

    public static function run(Application $app, string $code): int
    {
        if (PHP_SAPI !== 'cli') {
            return 1;
        }

        try {
            $registry = $app->make(CronRegistry::class);
            $task = $registry->get($code);

            if ($task === null) {
                fwrite(STDERR, "Cron task \"{$code}\" is not registered.\n");

                return 1;
            }

            echo $task->run(CronParams::options(self::params())), "\n";

            return 0;
        } catch (\Throwable $e) {
            fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
            error_log('Cron task "' . $code . '" failed: ' . $e->getMessage());

            return 1;
        }
    }
}
