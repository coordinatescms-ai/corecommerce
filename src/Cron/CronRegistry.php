<?php

namespace App\Cron;

/** The tasks the shop knows: the core ones and those added by plugins. A task row in the database runs only if its code is registered here. */
class CronRegistry
{
    public const CODE_PATTERN = '/^[a-z][a-z0-9_]{1,63}$/';

    /** @var array<string,CronTaskInterface> */
    private array $tasks = [];

    /** A second task with an existing code is ignored: a plugin must not take over a core task. */
    public function register(CronTaskInterface $task): bool
    {
        $code = $task->code();

        if (!preg_match(self::CODE_PATTERN, $code) || isset($this->tasks[$code]) || !self::scriptIsSafe($task->script())) {
            error_log("Cron task \"{$code}\" was not registered (bad or taken code, or unsafe script path).");

            return false;
        }

        $this->tasks[$code] = $task;

        return true;
    }

    public function get(string $code): ?CronTaskInterface
    {
        return $this->tasks[$code] ?? null;
    }

    /** @return array<string,CronTaskInterface> */
    public function all(): array
    {
        return $this->tasks;
    }

    public static function scriptIsSafe(string $script): bool
    {
        return (bool) preg_match('#^[A-Za-z0-9_][A-Za-z0-9_./-]*\.php$#', $script) && !str_contains($script, '..') && !str_contains($script, '//');
    }
}
