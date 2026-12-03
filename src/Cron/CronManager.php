<?php

namespace App\Cron;

use App\Services\SettingsService;

/**
 * The only thing the operating system starts (cron_manager.php, every minute): finds the tasks that are due,
 * starts each in its own PHP process, waits for them, records the result and sets the next run.
 *
 * - One manager at a time (a database lock): a tick that finds the previous one still working just leaves.
 * - While tasks run, the manager keeps looking for newly due ones, so a slow task never holds back `queue_work`.
 * - A missed run is not made up: the task runs once and the next time is counted from now.
 * - A task is stopped after its time limit. A failing task never stops the others.
 * - Output goes to temporary files, not pipes: pipes cannot be polled without blocking on Windows.
 */
class CronManager
{
    public const HEARTBEAT_KEY = 'cron.last_tick';
    public const MAX_PARALLEL = 4;
    /** After this many seconds the manager starts nothing new and leaves when the running tasks are done. */
    public const MAX_UPTIME = 600;
    public const OUTPUT_LIMIT = 2000;
    private const POLL_MICROSECONDS = 250000;
    private const DUE_CHECK_SECONDS = 2;
    private const HEARTBEAT_SECONDS = 20;
    private const KILL_GRACE_SECONDS = 3;

    public function __construct(private CronRepository $repository, private CronRegistry $registry, private SettingsService $settings)
    {
    }

    /**
     * @return array{locked:bool,started:int,ok:int,failed:int,skipped:int,interrupted:int}
     */
    public function run(): array
    {
        $result = ['locked' => false, 'started' => 0, 'ok' => 0, 'failed' => 0, 'skipped' => 0, 'interrupted' => 0];

        if (!$this->repository->lock()) {
            $result['locked'] = true;

            return $result;
        }

        try {
            $result['interrupted'] = $this->repository->recoverInterrupted();
            $this->heartbeat();
            $this->loop($result);
        } finally {
            $this->repository->unlock();
        }

        return $result;
    }

    /** @param array<string,int|bool> $result */
    private function loop(array &$result): void
    {
        $startedAt = time();
        $lastDue = 0;
        $lastBeat = time();
        /** @var array<string,array<string,mixed>> $running code => process */
        $running = [];

        while (true) {
            $now = time();
            $mayStart = $now - $startedAt < self::MAX_UPTIME;

            if ($mayStart && count($running) < self::MAX_PARALLEL && ($lastDue === 0 || $now - $lastDue >= self::DUE_CHECK_SECONDS || $running === [])) {
                $lastDue = $now;
                $nowUtc = CronRepository::utc();

                foreach ($this->repository->due($nowUtc, self::MAX_PARALLEL - count($running)) as $row) {
                    $process = $this->start($row, $result);

                    if ($process !== null) {
                        $running[$row['code']] = $process;
                    }
                }
            }

            // by reference: poll() remembers the exit code and the moment a task was asked to stop
            foreach (array_keys($running) as $code) {
                if ($this->poll($running[$code], $result)) {
                    unset($running[$code]);
                }
            }

            if ($running === []) {
                // nothing runs: leave unless another round of the due check may still find work this very second
                if (!$mayStart || $this->repository->due(CronRepository::utc(), 1) === []) {
                    return;
                }

                continue;
            }

            if ($now - $lastBeat >= self::HEARTBEAT_SECONDS) {
                $lastBeat = $now;
                $this->heartbeat();
            }

            usleep(self::POLL_MICROSECONDS);
        }
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,int|bool> $result
     * @return array<string,mixed>|null
     */
    private function start(array $row, array &$result): ?array
    {
        $code = (string) $row['code'];
        $manual = (int) $row['run_requested'] === 1;
        $enabled = (int) $row['is_enabled'] === 1;
        $now = new \DateTimeImmutable('now');
        $task = $this->registry->get($code);

        try {
            $next = $enabled ? CronExpression::parse((string) $row['schedule'])->next($now) : null;
        } catch (\InvalidArgumentException) {
            $this->repository->markSkipped($code, 'invalid_schedule', 'The schedule "' . $row['schedule'] . '" is not a valid cron expression; the task is switched off.', null, true);
            $result['skipped']++;

            return null;
        }

        $nextUtc = $next ? CronRepository::utc($next) : null;

        // a task of the admin ("custom") has no registered code behind it; any other row needs its task (its plugin may be off)
        $custom = (string) $row['title_key'] === '';

        if ($task === null && !$custom) {
            $this->repository->markSkipped($code, 'missing', 'The task is not registered (its plugin is switched off or removed).', $nextUtc);
            $result['skipped']++;

            return null;
        }

        $relative = (string) $row['script'];
        $script = CronScripts::isAllowed($relative, $task?->script()) ? CronScripts::resolve($relative) : null;

        if ($script === null) {
            $this->repository->markSkipped($code, 'missing', 'The script ' . $relative . ' was not found or is not allowed (only files of scripts/cron).', $nextUtc);
            $result['skipped']++;

            return null;
        }

        $out = $this->tempFile($code, 'out');
        $err = $this->tempFile($code, 'err');
        $env = array_merge(getenv() ?: [], ['CRON_TASK' => $code, 'CRON_PARAMS' => (string) ($row['params'] ?? '')]);
        $proc = proc_open([PHP_BINARY, $script, $code], [1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']], $pipes, BASE_PATH, $env);

        if (!is_resource($proc)) {
            $this->repository->markSkipped($code, 'failed', 'The process could not be started.', $nextUtc);
            $result['failed']++;
            @unlink($out);
            @unlink($err);

            return null;
        }

        $startedUtc = CronRepository::utc($now);
        $this->repository->markStarted($code, $startedUtc, $nextUtc);
        $runId = $this->repository->startRun($code, $startedUtc, $manual ? 'manual' : 'schedule');
        $result['started']++;

        return ['code' => $code, 'proc' => $proc, 'run_id' => $runId, 'out' => $out, 'err' => $err, 'started' => hrtime(true), 'timeout' => max(10, (int) $row['timeout_seconds']), 'killed_at' => null, 'timed_out' => false, 'exit' => null];
    }

    /**
     * @param array<string,mixed> $p
     * @param array<string,int|bool> $result
     * @return bool true when the process has finished and was recorded
     */
    private function poll(array &$p, array &$result): bool
    {
        $status = proc_get_status($p['proc']);

        // the exit code is given only once: keep it
        if (!$status['running'] && $p['exit'] === null) {
            $p['exit'] = (int) $status['exitcode'];
        }

        if ($status['running']) {
            $elapsed = (hrtime(true) - $p['started']) / 1e9;

            if ($elapsed > $p['timeout'] && $p['killed_at'] === null) {
                $p['timed_out'] = true;
                $p['killed_at'] = hrtime(true);
                proc_terminate($p['proc']);
            } elseif ($p['killed_at'] !== null && (hrtime(true) - $p['killed_at']) / 1e9 > self::KILL_GRACE_SECONDS) {
                proc_terminate($p['proc'], 9);
            }

            return false;
        }

        proc_close($p['proc']);
        $durationMs = (int) round((hrtime(true) - $p['started']) / 1e6);
        $text = trim(self::readFile($p['out']) . "\n" . self::readFile($p['err']));
        @unlink($p['out']);
        @unlink($p['err']);

        if ($p['timed_out']) {
            $state = 'timeout';
            $text = trim($text . "\nStopped after {$p['timeout']} seconds.");
        } else {
            $state = $p['exit'] === 0 ? 'ok' : 'failed';
        }

        $text = self::clean($text);
        $finished = CronRepository::utc();
        $this->repository->markFinished($p['code'], $finished, $state, $p['exit'], $durationMs, $text);
        $this->repository->finishRun($p['run_id'], $finished, $state, $p['exit'], $durationMs, $text);
        $this->repository->pruneRuns($p['code']);
        $result[$state === 'ok' ? 'ok' : 'failed']++;

        return true;
    }

    private function heartbeat(): void
    {
        try {
            $this->settings->setMany([self::HEARTBEAT_KEY => CronRepository::utc()]);
        } catch (\Throwable $e) {
            error_log('Cron heartbeat was not saved: ' . $e->getMessage());
        }
    }

    private function tempFile(string $code, string $kind): string
    {
        $dir = STORAGE_PATH . DIRECTORY_SEPARATOR . 'tmp';

        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        return $dir . DIRECTORY_SEPARATOR . 'cron_' . getmypid() . '_' . $code . '_' . bin2hex(random_bytes(3)) . '.' . $kind;
    }

    private static function readFile(string $path): string
    {
        $text = is_file($path) ? (string) @file_get_contents($path, false, null, 0, 65536) : '';

        return $text;
    }

    /** Valid UTF-8, no control characters, at most OUTPUT_LIMIT characters (the end is kept: that is where the error is). */
    public static function clean(string $text): string
    {
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        $text = preg_replace('/[^\P{C}\n\t]+/u', '', $text) ?? '';
        $text = trim($text);

        return mb_strlen($text) > self::OUTPUT_LIMIT ? '…' . mb_substr($text, -self::OUTPUT_LIMIT) : $text;
    }
}
