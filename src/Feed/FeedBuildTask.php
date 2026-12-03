<?php

declare(strict_types=1);

namespace App\Feed;

use App\Cron\CronTaskInterface;

/**
 * Rebuilds the feed file that the marketplace downloads. Does nothing while the integration is switched off.
 * A plugin gives the code, the texts and the schedule, and may change how the build is called and how the report is shown.
 */
abstract class FeedBuildTask implements CronTaskInterface
{
    /**
     * @param \Closure():object $feed the FeedService of the plugin (has build())
     * @param \Closure():object $settings the settings of the plugin (has enabled())
     */
    public function __construct(private \Closure $feed, private \Closure $settings)
    {
    }

    public function defaultSchedule(): string
    {
        return '0 * * * *';
    }
    public function defaultTimeout(): int
    {
        return 900;
    }
    public function script(): string
    {
        return CronTaskInterface::GENERIC_SCRIPT;
    }

    public function run(array $options = []): string
    {
        if (!($this->settings)()->enabled()) {
            return 'integration is off';
        }

        return $this->summary($this->build(($this->feed)()));
    }

    /** @return array<string,mixed> the report of the build */
    protected function build(object $feed): array
    {
        return $feed->build();
    }

    /** @param array<string,mixed> $report */
    protected function summary(array $report): string
    {
        return sprintf('items: %d, skipped: %d, seconds: %s', $report['items'], $report['skipped'], $report['seconds']);
    }
}
