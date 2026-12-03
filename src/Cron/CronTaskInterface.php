<?php

namespace App\Cron;

/**
 * A job the cron manager can run on a schedule. The core knows only this interface: a plugin registers its own tasks
 * in CronRegistry from its boot(), and they appear in System → Cron tasks, where the admin adds them and sets the schedule.
 *
 * Every task runs in its own PHP process: `php <script> <code>`. A plugin task can use the generic script
 * (CronTaskInterface::GENERIC_SCRIPT), which loads the enabled plugins and runs the task registered under the code.
 */
interface CronTaskInterface
{
    public const GENERIC_SCRIPT = 'scripts/cron/run_task.php';

    /** Stable id: small letters, digits, underscore; 2-64 characters. */
    public function code(): string;

    /** Translation key of the name shown in the admin. */
    public function titleKey(): string;

    /** Translation key of the short description. */
    public function descriptionKey(): string;

    /** Cron expression used when the task is added. */
    public function defaultSchedule(): string;

    /** Seconds after which the manager stops the process. */
    public function defaultTimeout(): int;

    /** Script of the task, relative to the project root (no "..", must end with .php). */
    public function script(): string;

    /**
     * The work itself. Returns a short text for the log; throws on failure (the process then exits with code 1).
     *
     * @param array<string,string> $options e.g. ['limit' => '50'] from bin/console
     */
    public function run(array $options = []): string;
}
