<?php

namespace App\Analytics;

/**
 * The period of the Analytics page: whole days, both ends included, counted by the database calendar
 * (the same clock that stamps orders.created_at and that the dashboard uses).
 */
final class AnalyticsPeriod
{
    public const RANGES = ['7d', '30d', '90d', 'this_month', 'last_month', 'custom'];
    public const DEFAULT_RANGE = '30d';
    public const MAX_DAYS = 366;

    private function __construct(
        public readonly string $range,
        public readonly \DateTimeImmutable $from,
        public readonly \DateTimeImmutable $to,
        /** Translation key of a notice when the request had to be corrected, otherwise null. */
        public readonly ?string $notice = null
    ) {
    }

    /** @param array<string,mixed> $query the GET parameters: range, from, to */
    public static function resolve(array $query, \DateTimeImmutable $today): self
    {
        $today = $today->setTime(0, 0);
        $range = is_string($query['range'] ?? null) ? $query['range'] : self::DEFAULT_RANGE;

        if (!in_array($range, self::RANGES, true)) {
            return self::preset(self::DEFAULT_RANGE, $today, 'analytics_notice_range');
        }

        if ($range !== 'custom') {
            return self::preset($range, $today);
        }

        $from = self::date($query['from'] ?? null);
        $to = self::date($query['to'] ?? null);

        if ($from === null || $to === null || $from > $to || $from > $today) {
            return self::preset(self::DEFAULT_RANGE, $today, 'analytics_notice_dates');
        }

        $notice = null;

        if ($to > $today) {
            $to = $today;
        }

        if ((int) $from->diff($to)->days + 1 > self::MAX_DAYS) {
            $from = $to->modify('-' . (self::MAX_DAYS - 1) . ' days');
            $notice = 'analytics_notice_long';
        }

        return new self('custom', $from, $to, $notice);
    }

    public function days(): int
    {
        return (int) $this->from->diff($this->to)->days + 1;
    }

    /** The period of the same length right before this one. */
    public function previous(): self
    {
        $days = $this->days();
        $to = $this->from->modify('-1 day');

        return new self('custom', $to->modify('-' . ($days - 1) . ' days'), $to);
    }

    /** First moment of the period (inclusive). */
    public function start(): string
    {
        return $this->from->format('Y-m-d') . ' 00:00:00';
    }

    /** First moment AFTER the period (exclusive): created_at < end(). */
    public function end(): string
    {
        return $this->to->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
    }

    /** @return array<string,string> the parameters that rebuild this period */
    public function query(): array
    {
        return $this->range === 'custom'
            ? ['range' => 'custom', 'from' => $this->from->format('Y-m-d'), 'to' => $this->to->format('Y-m-d')]
            : ['range' => $this->range];
    }

    private static function preset(string $range, \DateTimeImmutable $today, ?string $notice = null): self
    {
        [$from, $to] = match ($range) {
            '7d' => [$today->modify('-6 days'), $today],
            '90d' => [$today->modify('-89 days'), $today],
            'this_month' => [$today->modify('first day of this month'), $today],
            'last_month' => [$today->modify('first day of last month'), $today->modify('last day of last month')],
            default => [$today->modify('-29 days'), $today],
        };

        return new self($range, $from, $to, $notice);
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = \DateTimeImmutable::getLastErrors();

        return $date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) && $date->format('Y-m-d') === $value && (int) $date->format('Y') >= 2000 ? $date : null;
    }
}
