<?php

declare(strict_types=1);

namespace Modules\Mailer\Marketing;

use App\Cron\CronTaskService;
use CoreCommerce\Core\Application;

/**
 * Tells the administrator whether background sending can work and fixes what it can with one button. Mailings go in portions and need
 * the "queue" task of the scheduler of the shop (Cron tasks) to run every minute. This class only READS the scheduler and, on the
 * button, adds or switches on that one ready-made task through the core's own service; the core is not changed.
 * What it cannot do is start the scheduler itself on the server: that is one record at the hosting (the core's instruction shows it).
 */
final class BackgroundWork
{
    public const TASK = 'queue_work';

    public function __construct(private CronTaskService $cron)
    {
    }

    /**
     * @return array{manager:string,last_tick:string,task:string,sync:bool,ready:bool}
     *         manager: never|stale|ok (is the scheduler started by the server), task: missing|off|on (the queue task), sync: .env runs jobs after each page
     */
    public function status(): array
    {
        $health = $this->cron->health();
        $task = 'missing';

        foreach ($this->cron->rows() as $row) {
            if ($row['code'] === self::TASK) {
                $task = $row['is_enabled'] ? 'on' : 'off';
            }
        }

        $sync = (string) Application::getInstance()->getConfig('queue.driver') === 'sync';

        return [
            'manager' => $health['state'], 'last_tick' => $health['last_tick'] ? $health['last_tick']->format('Y-m-d H:i') : '', 'task' => $task, 'sync' => $sync,
            'ready' => $sync || ($health['state'] === 'ok' && $task === 'on'),
        ];
    }

    /** Adds the queue task to the scheduler (every minute) or switches it on. @return string|null translation key of an error */
    public function enable(): ?string
    {
        $state = $this->status()['task'];

        if ($state === 'on') {
            return null;
        }

        if ($state === 'off') {
            return $this->cron->toggle(self::TASK);
        }

        $add = $this->cron->addable()[self::TASK] ?? null;

        if ($add === null) {
            return 'error_cron_task_unknown';
        }

        $input = array_map(fn ($v): string => is_bool($v) ? ($v ? '1' : '') : (is_scalar($v) ? (string) $v : ''), $add['form']);
        $result = $this->cron->save(null, $input + ['code' => self::TASK, 'is_enabled' => '1', 'name' => '']);

        return $result['saved'] ? null : (string) (reset($result['errors']) ?: 'error_generic');
    }
}
