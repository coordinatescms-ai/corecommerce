<?php

namespace App\Cron\Tasks;

use App\Cron\CronTaskInterface;
use App\Seo\Sitemap\SitemapService;

/** Writes sitemap.xml and the maps of the types into public/: static files, nothing is built while a crawler waits. */
final class SitemapTask implements CronTaskInterface
{
    /** @param \Closure():SitemapService $sitemap */
    public function __construct(private \Closure $sitemap)
    {
    }

    public function code(): string
    {
        return 'sitemap';
    }
    public function titleKey(): string
    {
        return 'cron_task_sitemap';
    }
    public function descriptionKey(): string
    {
        return 'cron_task_sitemap_desc';
    }
    public function defaultSchedule(): string
    {
        return '15 * * * *';
    }
    public function defaultTimeout(): int
    {
        return 600;
    }
    public function script(): string
    {
        return 'scripts/cron/sitemap.php';
    }

    public function run(array $options = []): string
    {
        $limit = isset($options['limit']) ? max(1, min((int) $options['limit'], 50000)) : null;

        try {
            $report = ($this->sitemap)()->generate($limit);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException(str_starts_with($e->getMessage(), 'sitemap_error_') ? $e->getMessage() : 'sitemap_error_failed: ' . $e->getMessage());
        }

        return sprintf('sitemap: %d urls in %d files', $report['urls'], count($report['files']));
    }
}
