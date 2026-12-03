<?php

namespace App\Cron;

/**
 * The schedule form of the admin: a few friendly presets that are turned into a cron expression (the only thing stored),
 * and the way back, so an expression written by hand opens as "custom" while a preset one opens as the preset.
 */
final class SchedulePreset
{
    public const TYPES = ['minutes', 'hourly', 'daily', 'weekly', 'monthly', 'custom'];

    /** @return array<string,mixed> the form values for an expression */
    public static function describe(string $expression): array
    {
        $v = ['schedule_type' => 'custom', 'every_minutes' => 5, 'hourly_minute' => 0, 'time' => '03:00', 'weekday' => 1, 'month_day' => 1, 'custom_expression' => $expression];
        $e = preg_replace('/\s+/', ' ', trim($expression)) ?? '';

        if ($e === '* * * * *') {
            return ['schedule_type' => 'minutes', 'every_minutes' => 1] + $v;
        }

        if (preg_match('/^\*\/(\d{1,2}) \* \* \* \*$/', $e, $m) && (int) $m[1] >= 1 && (int) $m[1] <= 59) {
            return ['schedule_type' => 'minutes', 'every_minutes' => (int) $m[1]] + $v;
        }

        if (preg_match('/^(\d{1,2}) \* \* \* \*$/', $e, $m) && (int) $m[1] <= 59) {
            return ['schedule_type' => 'hourly', 'hourly_minute' => (int) $m[1]] + $v;
        }

        if (preg_match('/^(\d{1,2}) (\d{1,2}) (\*|\d|[12]\d|3[01]) \* (\*|[0-7])$/', $e, $m) && (int) $m[1] <= 59 && (int) $m[2] <= 23) {
            $time = sprintf('%02d:%02d', $m[2], $m[1]);

            if ($m[3] === '*' && $m[4] === '*') {
                return ['schedule_type' => 'daily', 'time' => $time] + $v;
            }

            if ($m[3] === '*') {
                return ['schedule_type' => 'weekly', 'time' => $time, 'weekday' => (int) $m[4] % 7] + $v;
            }

            if ($m[4] === '*' && (int) $m[3] >= 1 && (int) $m[3] <= 28) {
                return ['schedule_type' => 'monthly', 'time' => $time, 'month_day' => (int) $m[3]] + $v;
            }
        }

        return $v;
    }

    /**
     * Builds the expression from the posted form.
     *
     * @param array<string,mixed> $input
     * @return array{expression:string,error:?string}
     */
    public static function build(array $input): array
    {
        $text = fn (string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';
        $type = $text('schedule_type');

        if (!in_array($type, self::TYPES, true)) {
            return ['expression' => '', 'error' => 'error_cron_schedule_type'];
        }

        if ($type === 'custom') {
            $expression = $text('custom_expression');

            try {
                return ['expression' => CronExpression::parse($expression)->expression(), 'error' => null];
            } catch (\InvalidArgumentException $e) {
                return ['expression' => '', 'error' => $e->getMessage()];
            }
        }

        if ($type === 'minutes') {
            $n = self::int($text('every_minutes'), 1, 59);

            return $n === null ? ['expression' => '', 'error' => 'error_cron_every_minutes'] : ['expression' => $n === 1 ? '* * * * *' : "*/{$n} * * * *", 'error' => null];
        }

        if ($type === 'hourly') {
            $m = self::int($text('hourly_minute'), 0, 59);

            return $m === null ? ['expression' => '', 'error' => 'error_cron_hourly_minute'] : ['expression' => "{$m} * * * *", 'error' => null];
        }

        if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $text('time'), $t)) {
            return ['expression' => '', 'error' => 'error_cron_time'];
        }

        $minute = (int) $t[2];
        $hour = (int) $t[1];

        if ($type === 'daily') {
            return ['expression' => "{$minute} {$hour} * * *", 'error' => null];
        }

        if ($type === 'weekly') {
            $d = self::int($text('weekday'), 0, 6);

            return $d === null ? ['expression' => '', 'error' => 'error_cron_weekday'] : ['expression' => "{$minute} {$hour} * * {$d}", 'error' => null];
        }

        // monthly: up to the 28th, so every month has the day
        $d = self::int($text('month_day'), 1, 28);

        return $d === null ? ['expression' => '', 'error' => 'error_cron_month_day'] : ['expression' => "{$minute} {$hour} {$d} * *", 'error' => null];
    }

    private static function int(string $value, int $min, int $max): ?int
    {
        if (!preg_match('/^\d{1,3}$/', $value)) {
            return null;
        }

        $n = (int) $value;

        return $n >= $min && $n <= $max ? $n : null;
    }
}
