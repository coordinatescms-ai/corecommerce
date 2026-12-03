<?php

namespace App\Monitoring;

use CoreCommerce\Core\Database\Connection;

/**
 * "Login monitoring" of the System page.
 *
 * Every result of a login attempt is written to login_events (success | failed | blocked | throttled).
 * The summary looks at the last WINDOW_SECONDS and gives one of four levels:
 *   ok       - no failed attempts;
 *   notice   - a few single failures (a mistyped password);
 *   warning  - many failures, a lockout, or one address trying several accounts;
 *   danger   - looks like password guessing (a lot of failures, repeated lockouts, a success right after many failures).
 * All thresholds are the constants below, so they are easy to tune.
 */
class LoginMonitor
{
    public const WINDOW_SECONDS = 900;
    public const RETENTION_DAYS = 30;

    public const EVENT_SUCCESS = 'success';
    public const EVENT_FAILED = 'failed';
    public const EVENT_BLOCKED = 'blocked';
    public const EVENT_THROTTLED = 'throttled';

    public const WARN_FAILED = 5;
    public const DANGER_FAILED = 20;
    public const WARN_IP_FAILED = 5;
    public const DANGER_IP_FAILED = 10;
    public const WARN_IP_ACCOUNTS = 3;
    public const DANGER_IP_ACCOUNTS = 5;
    public const WARN_THROTTLED = 1;
    public const DANGER_THROTTLED = 3;
    public const DANGER_SUCCESS_AFTER = 5;

    private const EVENTS = [self::EVENT_SUCCESS, self::EVENT_FAILED, self::EVENT_BLOCKED, self::EVENT_THROTTLED];

    /** Records one attempt. It never throws: monitoring must not break a login. */
    public function record(string $event, string $email, string $ip, string $userAgent = ''): void
    {
        if (!in_array($event, self::EVENTS, true)) {
            return;
        }

        try {
            $pdo = Connection::getInstance();
            $email = strtolower(trim($email));
            $pdo->prepare('INSERT INTO login_events (event, email_hash, email_hint, ip, user_agent) VALUES (?, ?, ?, ?, ?)')
                ->execute([$event, hash('sha256', $email), self::mask($email), mb_substr($ip, 0, 45), mb_substr(self::clean($userAgent), 0, 160)]);

            if (random_int(1, 50) === 1) {
                $pdo->exec('DELETE FROM login_events WHERE created_at < (NOW() - INTERVAL ' . (int) self::RETENTION_DAYS . ' DAY)');
            }
        } catch (\Throwable $e) {
            error_log('Login monitor failed: ' . $e->getMessage());
        }
    }

    /**
     * @return array{level:string,window_minutes:int,failed:int,throttled:int,success:int,ips:int,failed_day:int,
     *               findings:list<array{key:string,params:array<string,int|string>}>,recent:list<array{ts:int,event:string,email:string,ip:string}>}
     */
    public function summary(): array
    {
        $empty = ['level' => 'ok', 'window_minutes' => intdiv(self::WINDOW_SECONDS, 60), 'failed' => 0, 'throttled' => 0, 'success' => 0, 'ips' => 0, 'failed_day' => 0, 'findings' => [], 'recent' => []];

        try {
            $pdo = Connection::getInstance();
            $window = (int) self::WINDOW_SECONDS;
            $rows = $pdo->query("SELECT event, email_hash, email_hint, ip, UNIX_TIMESTAMP(created_at) AS ts FROM login_events WHERE created_at > (NOW() - INTERVAL {$window} SECOND) ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);
            $day = (int) $pdo->query("SELECT COUNT(*) FROM login_events WHERE event IN ('failed','blocked') AND created_at > (NOW() - INTERVAL 1 DAY)")->fetchColumn();
        } catch (\Throwable $e) {
            error_log('Login monitor summary failed: ' . $e->getMessage());

            return $empty;
        }

        $failed = 0;
        $throttled = 0;
        $success = 0;
        $perIp = [];
        $accounts = [];
        $streak = [];
        $successAfter = [];

        foreach ($rows as $row) {
            $ip = (string) $row['ip'];

            switch ($row['event']) {
                case self::EVENT_FAILED:
                case self::EVENT_BLOCKED:
                    $failed++;
                    $perIp[$ip] = ($perIp[$ip] ?? 0) + 1;
                    $accounts[$ip][(string) $row['email_hash']] = true;
                    $streak[$ip] = ($streak[$ip] ?? 0) + 1;
                    break;
                case self::EVENT_THROTTLED:
                    $throttled++;
                    break;
                case self::EVENT_SUCCESS:
                    $success++;

                    if (($streak[$ip] ?? 0) >= self::DANGER_SUCCESS_AFTER) {
                        $successAfter[$ip] = $streak[$ip];
                    }

                    $streak[$ip] = 0;
                    break;
            }
        }

        $level = 0;
        $findings = [];
        $raise = static function (int $to) use (&$level): void {
            $level = max($level, $to);
        };

        if ($failed > 0) {
            $raise(1);
        }

        if ($failed >= self::WARN_FAILED) {
            $raise(2);
        }

        if ($failed >= self::DANGER_FAILED) {
            $raise(3);
            $findings[] = ['key' => 'lm_finding_many_failed', 'params' => ['count' => $failed]];
        }

        if ($throttled >= self::WARN_THROTTLED) {
            $raise($throttled >= self::DANGER_THROTTLED ? 3 : 2);
            $findings[] = ['key' => 'lm_finding_throttled', 'params' => ['count' => $throttled]];
        }

        arsort($perIp);

        foreach ($perIp as $ip => $count) {
            $accountCount = count($accounts[$ip] ?? []);

            if ($count >= self::WARN_IP_FAILED) {
                $raise($count >= self::DANGER_IP_FAILED ? 3 : 2);
                $findings[] = ['key' => 'lm_finding_ip_failed', 'params' => ['ip' => $ip, 'count' => $count]];
            }

            if ($accountCount >= self::WARN_IP_ACCOUNTS) {
                $raise($accountCount >= self::DANGER_IP_ACCOUNTS ? 3 : 2);
                $findings[] = ['key' => 'lm_finding_ip_accounts', 'params' => ['ip' => $ip, 'count' => $accountCount]];
            }
        }

        foreach ($successAfter as $ip => $count) {
            $raise(3);
            $findings[] = ['key' => 'lm_finding_success_after', 'params' => ['ip' => $ip, 'count' => $count]];
        }

        $recent = [];

        foreach (array_slice(array_reverse($rows), 0, 200) as $row) {
            if ($row['event'] === self::EVENT_SUCCESS) {
                continue;
            }

            $recent[] = ['ts' => (int) $row['ts'], 'event' => (string) $row['event'], 'email' => (string) $row['email_hint'], 'ip' => (string) $row['ip']];

            if (count($recent) >= 10) {
                break;
            }
        }

        return [
            'level' => ['ok', 'notice', 'warning', 'danger'][$level],
            'window_minutes' => intdiv(self::WINDOW_SECONDS, 60),
            'failed' => $failed,
            'throttled' => $throttled,
            'success' => $success,
            'ips' => count($perIp),
            'failed_day' => $day,
            'findings' => array_slice($findings, 0, 6),
            'recent' => $recent,
        ];
    }

    /** "anna@example.com" -> "a***@example.com": enough to recognise an account, not enough to leak it. */
    public static function mask(string $email): string
    {
        $at = strrpos($email, '@');

        if ($at === false || $at === 0) {
            return mb_substr(self::clean($email), 0, 1) . '***';
        }

        return mb_substr(self::clean(substr($email, 0, $at)), 0, 1) . '***' . self::clean(substr($email, $at));
    }

    private static function clean(string $value): string
    {
        return (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', mb_scrub($value, 'UTF-8'));
    }
}
