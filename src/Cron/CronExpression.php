<?php

namespace App\Cron;

/**
 * A five-field cron expression: minute hour day-of-month month day-of-week.
 * Supports `*`, lists (1,15), ranges (1-5), steps (*\/5, 10-30/5) and the English names of months and weekdays.
 * Like the classic cron, when both day-of-month and day-of-week are restricted a day matches if EITHER fits.
 * Times are read in the time zone of the DateTimeImmutable that is given to next(): the shop time zone.
 */
final class CronExpression
{
    /** Looking further than this finds nothing sensible: an expression such as "0 0 31 2 *" never happens. */
    private const HORIZON_YEARS = 8;
    private const MAX_STEPS = 200000;

    private const NAMES = [
        'month' => ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12],
        'weekday' => ['sun' => 0, 'mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6],
    ];

    /** @param array<int,bool> $minutes @param array<int,bool> $hours @param array<int,bool> $days @param array<int,bool> $months @param array<int,bool> $weekdays */
    private function __construct(
        private string $expression,
        private array $minutes,
        private array $hours,
        private array $days,
        private array $months,
        private array $weekdays,
        private bool $dayRestricted,
        private bool $weekdayRestricted
    ) {
    }

    /**
     * @throws \InvalidArgumentException the message is a translation key (error_cron_schedule_*)
     */
    public static function parse(string $expression): self
    {
        $expression = trim(preg_replace('/\s+/', ' ', $expression) ?? '');

        if ($expression === '' || strlen($expression) > 100) {
            throw new \InvalidArgumentException('error_cron_schedule_fields');
        }

        $parts = explode(' ', $expression);

        if (count($parts) !== 5) {
            throw new \InvalidArgumentException('error_cron_schedule_fields');
        }

        $weekdays = self::field($parts[4], 0, 7, self::NAMES['weekday']);

        // 7 is Sunday as well
        if ($weekdays[7] ?? false) {
            $weekdays[0] = true;
        }

        unset($weekdays[7]);

        return new self(
            implode(' ', $parts),
            self::field($parts[0], 0, 59),
            self::field($parts[1], 0, 23),
            self::field($parts[2], 1, 31),
            self::field($parts[3], 1, 12, self::NAMES['month']),
            $weekdays,
            !str_starts_with($parts[2], '*'),
            !str_starts_with($parts[4], '*')
        );
    }

    public static function isValid(string $expression): bool
    {
        try {
            self::parse($expression);

            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    public function expression(): string
    {
        return $this->expression;
    }

    public function matches(\DateTimeImmutable $time): bool
    {
        return ($this->months[(int) $time->format('n')] ?? false)
            && $this->dayMatches($time)
            && ($this->hours[(int) $time->format('G')] ?? false)
            && ($this->minutes[(int) $time->format('i')] ?? false);
    }

    /**
     * The first matching minute STRICTLY after $after (seconds are ignored), in the time zone of $after.
     * Null when the expression never happens within the next years (31 February).
     */
    public function next(\DateTimeImmutable $after): ?\DateTimeImmutable
    {
        $t = $after->setTime((int) $after->format('G'), (int) $after->format('i'), 0)->modify('+1 minute');
        $limit = $t->modify('+' . self::HORIZON_YEARS . ' years')->getTimestamp();

        for ($i = 0; $i < self::MAX_STEPS && $t->getTimestamp() <= $limit; $i++) {
            $before = $t->getTimestamp();

            if (!($this->months[(int) $t->format('n')] ?? false)) {
                $t = $t->modify('first day of next month')->setTime(0, 0);
            } elseif (!$this->dayMatches($t)) {
                $t = $t->modify('+1 day')->setTime(0, 0);
            } elseif (!($this->hours[(int) $t->format('G')] ?? false)) {
                $t = $t->setTime((int) $t->format('G'), 0)->modify('+1 hour');
            } elseif (!($this->minutes[(int) $t->format('i')] ?? false)) {
                $t = $t->modify('+1 minute');
            } else {
                return $t;
            }

            // A change of the clock (summer time) must never send the search backwards or keep it in place.
            if ($t->getTimestamp() <= $before) {
                $t = $t->setTimestamp($before + 60);
            }
        }

        return null;
    }

    private function dayMatches(\DateTimeImmutable $t): bool
    {
        $day = $this->days[(int) $t->format('j')] ?? false;
        $weekday = $this->weekdays[(int) $t->format('w')] ?? false;

        if ($this->dayRestricted && $this->weekdayRestricted) {
            return $day || $weekday;
        }

        return $day && $weekday;
    }

    /**
     * @param array<string,int> $names
     * @return array<int,bool> allowed value => true
     */
    private static function field(string $field, int $min, int $max, array $names = []): array
    {
        $allowed = [];

        foreach (explode(',', strtolower($field)) as $part) {
            if ($part === '' || !preg_match('/^(\*|[a-z0-9]+(?:-[a-z0-9]+)?)(?:\/(\d{1,3}))?$/', $part, $m)) {
                throw new \InvalidArgumentException('error_cron_schedule_value');
            }

            $step = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : 1;

            if ($step < 1) {
                throw new \InvalidArgumentException('error_cron_schedule_value');
            }

            if ($m[1] === '*') {
                $from = $min;
                $to = $max;
            } elseif (str_contains($m[1], '-')) {
                [$a, $b] = explode('-', $m[1]);
                $from = self::number($a, $names);
                $to = self::number($b, $names);
            } else {
                $from = self::number($m[1], $names);
                // "5/10" means from 5 to the end, like "5-59/10"
                $to = isset($m[2]) && $m[2] !== '' ? $max : $from;
            }

            if ($from < $min || $to > $max || $from > $to) {
                throw new \InvalidArgumentException('error_cron_schedule_value');
            }

            for ($v = $from; $v <= $to; $v += $step) {
                $allowed[$v] = true;
            }
        }

        return $allowed;
    }

    /** @param array<string,int> $names */
    private static function number(string $token, array $names): int
    {
        if (ctype_digit($token) && strlen($token) <= 2) {
            return (int) $token;
        }

        if (isset($names[$token])) {
            return $names[$token];
        }

        throw new \InvalidArgumentException('error_cron_schedule_value');
    }
}
