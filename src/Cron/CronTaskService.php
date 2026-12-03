<?php

namespace App\Cron;

use App\Services\SettingsService;

/** What the "Cron tasks" block of System → needs: the list, adding, changing the schedule, switching on/off, "run now", the log. */
class CronTaskService
{
    public const TIMEOUT_MIN = 10;
    public const TIMEOUT_MAX = 3600;
    /** The manager is considered not running when it has not reported for this long. */
    public const STALE_MINUTES = 10;

    public function __construct(private CronRepository $repository, private CronRegistry $registry, private SettingsService $settings)
    {
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function rows(): array
    {
        $rows = [];

        foreach ($this->repository->all() as $row) {
            $task = $this->registry->get((string) $row['code']);
            $preset = SchedulePreset::describe((string) $row['schedule']);

            $rows[] = [
                'code' => (string) $row['code'],
                'title_key' => $task ? $task->titleKey() : (string) $row['title_key'],
                'title' => (string) ($row['title'] ?? ''),
                'is_custom' => (string) $row['title_key'] === '',
                'script' => (string) $row['script'],
                'params' => (string) ($row['params'] ?? ''),
                'description_key' => $task?->descriptionKey(),
                'registered' => $task !== null || (string) $row['title_key'] === '',
                'schedule' => (string) $row['schedule'],
                'summary' => self::summary($preset),
                'form' => $preset + ['timeout_seconds' => (int) $row['timeout_seconds'], 'is_enabled' => (int) $row['is_enabled'] === 1, 'script' => (string) $row['script'], 'params' => (string) ($row['params'] ?? '')],
                'is_enabled' => (int) $row['is_enabled'] === 1,
                'timeout_seconds' => (int) $row['timeout_seconds'],
                'next_run' => $this->local($row['next_run']),
                'last_run' => $this->local($row['last_run']),
                'last_status' => $row['last_status'] !== null ? (string) $row['last_status'] : null,
                'last_duration_ms' => $row['last_duration_ms'] !== null ? (int) $row['last_duration_ms'] : null,
                'last_output' => (string) ($row['last_output'] ?? ''),
                'running' => $row['running_since'] !== null,
                'run_requested' => (int) $row['run_requested'] === 1,
            ];
        }

        return $rows;
    }

    /** @return array<string,array{code:string,title_key:string,description_key:string,schedule:string,timeout:int,form:array<string,mixed>}> registered tasks that have no row yet */
    public function addable(): array
    {
        $have = array_column($this->repository->all(), 'code');
        $list = [];

        foreach ($this->registry->all() as $code => $task) {
            if (!in_array($code, $have, true)) {
                $list[$code] = ['code' => $code, 'title_key' => $task->titleKey(), 'description_key' => $task->descriptionKey(), 'schedule' => $task->defaultSchedule(), 'timeout' => $task->defaultTimeout(), 'script' => $task->script(), 'form' => SchedulePreset::describe($task->defaultSchedule()) + ['timeout_seconds' => $task->defaultTimeout(), 'script' => $task->script()]];
            }
        }

        return $list;
    }

    /**
     * Is the manager started by the operating system? Its last report decides.
     *
     * @return array{state:string,last_tick:?\DateTimeImmutable}
     */
    public function health(): array
    {
        $tick = $this->local($this->settings->get(CronManager::HEARTBEAT_KEY));

        if ($tick === null) {
            return ['state' => 'never', 'last_tick' => null];
        }

        $stale = (new \DateTimeImmutable('now'))->getTimestamp() - $tick->getTimestamp() > self::STALE_MINUTES * 60;

        return ['state' => $stale ? 'stale' : 'ok', 'last_tick' => $tick];
    }

    /** @return array<string,mixed> the form of a new task: an own task, with the first script of the list */
    public function emptyValues(): array
    {
        $scripts = CronScripts::available();

        return ['code' => '', 'name' => '', 'script' => $scripts[0] ?? '', 'params' => ''] + SchedulePreset::describe('*/5 * * * *') + ['timeout_seconds' => 300, 'is_enabled' => true];
    }

    /** @return array<int,string> script files that can be chosen */
    public function scripts(): array
    {
        return CronScripts::available();
    }

    /**
     * Adds ($code = null) or changes a task. A new task is an own task of the admin (name + script + parameters), unless
     * the code of a registered task that is not added yet is given: then it is that task.
     *
     * @param array<string,mixed> $input
     * @param \Closure|null $defaultName fn(string $titleKey): string, the translated name; a name equal to it is not stored (the task keeps the name in the language of the page)
     * @return array{saved:bool,values:array<string,mixed>,errors:array<string,string>}
     */
    public function save(?string $code, array $input, ?\Closure $defaultName = null): array
    {
        $text = fn (string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';
        $errors = [];
        $creating = $code === null;
        $existing = $creating ? null : $this->repository->find($code);
        $given = $creating ? $text('code') : (string) $code;
        $task = $given !== '' ? $this->registry->get($given) : null;
        $values = [
            'code' => $given,
            'name' => $text('name'),
            'script' => $text('script'),
            'params' => $text('params'),
            'schedule_type' => $text('schedule_type'),
            'every_minutes' => $text('every_minutes'),
            'hourly_minute' => $text('hourly_minute'),
            'time' => $text('time'),
            'weekday' => $text('weekday'),
            'month_day' => $text('month_day'),
            'custom_expression' => $text('custom_expression'),
            'timeout_seconds' => $text('timeout_seconds'),
            'is_enabled' => ($input['is_enabled'] ?? '') === '1',
        ];

        // which kind of task: registered (core or plugin) or the admin's own
        if ($creating) {
            if ($given !== '' && ($task === null || !preg_match(CronRegistry::CODE_PATTERN, $given))) {
                $errors['code'] = 'error_cron_task_unknown';
            } elseif ($given !== '' && $this->repository->find($given) !== null) {
                $errors['code'] = 'error_cron_task_taken';
            }

            $custom = $given === '';
        } elseif ($existing === null) {
            $errors['code'] = 'error_cron_task_unknown';
            $custom = false;
        } else {
            $custom = (string) $existing['title_key'] === '';
        }

        // name: required for an own task; a registered task may keep its own (translated) name
        $name = $values['name'];

        if ($name !== '' && (mb_strlen($name) > 120 || preg_match('/[\x00-\x1F\x7F]/u', $name) || !mb_check_encoding($name, 'UTF-8'))) {
            $errors['name'] = 'error_cron_name';
        } elseif ($custom && mb_strlen($name) < 2) {
            $errors['name'] = 'error_cron_name';
        }

        // script: only files of scripts/cron (or the script of the registered task itself)
        $script = $values['script'] !== '' ? $values['script'] : ($task ? $task->script() : '');

        if ($script === '' || !CronScripts::isAllowed($script, $task?->script())) {
            $errors['script'] = 'error_cron_script';
        }

        $params = CronParams::parse($values['params']);

        if ($params['error'] !== null) {
            $errors['params'] = $params['error'];
        }

        $built = SchedulePreset::build($input);
        $next = null;

        if ($built['error'] !== null) {
            $errors['schedule'] = $built['error'];
        } else {
            $next = CronExpression::parse($built['expression'])->next(new \DateTimeImmutable('now'));

            if ($next === null) {
                $errors['schedule'] = 'error_cron_schedule_never';
            }
        }

        $timeout = $values['timeout_seconds'];

        if (!preg_match('/^\d{1,5}$/', $timeout) || (int) $timeout < self::TIMEOUT_MIN || (int) $timeout > self::TIMEOUT_MAX) {
            $errors['timeout_seconds'] = 'error_cron_timeout';
        }

        if ($errors !== []) {
            return ['saved' => false, 'values' => $values, 'errors' => $errors];
        }

        // the translated default name is not stored: the task then follows the language of the admin
        $title = $name === '' || (!$custom && $task !== null && $defaultName !== null && $name === $defaultName($task->titleKey())) ? null : $name;
        $nextUtc = $values['is_enabled'] ? CronRepository::utc($next) : null;

        if ($creating) {
            $newCode = $given !== '' ? $given : $this->newCode();
            $this->repository->insert($newCode, $task ? $task->titleKey() : '', $title, $script, $params['value'], $built['expression'], $values['is_enabled'], (int) $timeout, $nextUtc);
        } else {
            $this->repository->update((string) $code, $title, $script, $params['value'], $built['expression'], $values['is_enabled'], (int) $timeout, $nextUtc);
        }

        return ['saved' => true, 'values' => $values, 'errors' => []];
    }

    /** The code of an own task: not typed by the admin, never taken twice. */
    private function newCode(): string
    {
        do {
            $code = 'custom_' . bin2hex(random_bytes(4));
        } while ($this->repository->find($code) !== null || $this->registry->get($code) !== null);

        return $code;
    }

    /** @return string|null a translation key of the error */
    public function toggle(string $code): ?string
    {
        $row = $this->repository->find($code);

        if ($row === null) {
            return 'error_cron_task_unknown';
        }

        $enable = (int) $row['is_enabled'] !== 1;
        $next = null;

        if ($enable) {
            try {
                $next = CronExpression::parse((string) $row['schedule'])->next(new \DateTimeImmutable('now'));
            } catch (\InvalidArgumentException) {
                $next = null;
            }

            if ($next === null) {
                return 'error_cron_schedule_never';
            }
        }

        $this->repository->setEnabled($code, $enable, $next ? CronRepository::utc($next) : null);

        return null;
    }

    public function delete(string $code): ?string
    {
        $row = $this->repository->find($code);

        if ($row === null) {
            return 'error_cron_task_unknown';
        }

        if ($row['running_since'] !== null) {
            return 'error_cron_task_running';
        }

        $this->repository->delete($code);

        return null;
    }

    /** "Run now": the manager takes the task on its next tick. */
    public function requestRun(string $code): ?string
    {
        $row = $this->repository->find($code);

        if ($row === null) {
            return 'error_cron_task_unknown';
        }

        if ($this->registry->get($code) === null && (string) $row['title_key'] !== '') {
            return 'error_cron_task_not_registered';
        }

        return $this->repository->requestRun($code) ? null : 'error_cron_task_running';
    }

    /** @return array<int,array<string,mixed>>|null null when there is no such task */
    public function history(string $code): ?array
    {
        if ($this->repository->find($code) === null) {
            return null;
        }

        return array_map(fn (array $r): array => [
            'started' => $this->local($r['started_at']),
            'duration_ms' => $r['duration_ms'] !== null ? (int) $r['duration_ms'] : null,
            'status' => (string) $r['status'],
            'exit_code' => $r['exit_code'] !== null ? (int) $r['exit_code'] : null,
            'trigger' => (string) $r['trigger_type'],
            'output' => (string) ($r['output'] ?? ''),
        ], $this->repository->history($code, 30));
    }

    /** A UTC string of the database as a time in the shop time zone. */
    private function local(?string $utc): ?\DateTimeImmutable
    {
        if ($utc === null || $utc === '') {
            return null;
        }

        try {
            return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The sentence under a task: a translation key and its parameters.
     *
     * @param array<string,mixed> $preset
     * @return array{key:string,params:array<string,string>}
     */
    private static function summary(array $preset): array
    {
        return match ($preset['schedule_type']) {
            'minutes' => (int) $preset['every_minutes'] === 1 ? ['key' => 'cron_summary_every_minute', 'params' => []] : ['key' => 'cron_summary_minutes', 'params' => ['count' => (string) $preset['every_minutes']]],
            'hourly' => ['key' => 'cron_summary_hourly', 'params' => ['minute' => sprintf('%02d', $preset['hourly_minute'])]],
            'daily' => ['key' => 'cron_summary_daily', 'params' => ['time' => (string) $preset['time']]],
            'weekly' => ['key' => 'cron_summary_weekly', 'params' => ['time' => (string) $preset['time'], 'day_key' => 'cron_weekday_' . (int) $preset['weekday']]],
            'monthly' => ['key' => 'cron_summary_monthly', 'params' => ['time' => (string) $preset['time'], 'day' => (string) $preset['month_day']]],
            default => ['key' => 'cron_summary_custom', 'params' => []],
        };
    }
}
