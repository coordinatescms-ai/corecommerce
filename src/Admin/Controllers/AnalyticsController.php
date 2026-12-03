<?php

namespace App\Admin\Controllers;

use App\Admin\LineChart;
use App\Analytics\AnalyticsExport;
use App\Analytics\AnalyticsPeriod;
use App\Analytics\AnalyticsService;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Security\Auth;

/** Admin → Analytics: one page of numbers for a period (and the previous period for comparison) and the CSV of each block. */
class AnalyticsController extends BaseController
{
    public function index()
    {
        [$period, $compare, $currency, $available, $query] = $this->params();
        $service = $this->service();
        $report = $service->report($period, $compare, $currency);
        $translator = $this->make('translator');
        $locale = $this->make('locale');

        $days = $report['days'];
        $series = [array_column($days, 'revenue')];

        if ($compare && $report['previous_days'] !== null) {
            $series[] = array_column($report['previous_days'], 'revenue');
        }

        $charts = LineChart::buildMany($series);
        $statusTotal = array_sum(array_column($report['statuses'], 'orders'));
        $lost = 0;

        foreach ($report['statuses'] as $row) {
            if (in_array($row['status'], ['cancelled', 'returned'], true)) {
                $lost += $row['orders'];
            }
        }

        $ranges = [];

        foreach (AnalyticsPeriod::RANGES as $range) {
            $ranges[] = ['key' => $range, 'label' => $translator->trans('analytics_range_' . $range)];
        }

        $summary = $report['summary'];
        $previous = $report['previous_summary'];
        $deltas = $previous === null ? null : [
            'revenue' => AnalyticsService::delta($summary['revenue'], $previous['revenue']),
            'orders' => AnalyticsService::delta($summary['orders'], $previous['orders']),
            'average' => AnalyticsService::delta($summary['average'], $previous['average']),
            'buyers' => AnalyticsService::delta($summary['buyers'], $previous['buyers']),
        ];

        $this->view('admin/analytics/index', [
            'user' => Auth::user(),
            'period' => $period,
            'previous_period' => $compare ? $period->previous() : null,
            'compare' => $compare,
            'currency_code' => $currency,
            'currencies' => $available,
            'ranges' => $ranges,
            'max_days' => AnalyticsPeriod::MAX_DAYS,
            'today' => $service->today(),
            'report' => $report,
            'deltas' => $deltas,
            'charts' => $charts,
            'status_total' => $statusTotal,
            'status_lost' => $lost,
            'stock' => $service->lowStock(),
            'low_stock' => AnalyticsService::LOW_STOCK,
            'top' => AnalyticsService::TOP,
            'query' => http_build_query($query),
            'sections' => AnalyticsExport::SECTIONS,
            'locale_code' => $locale->getLocale(),
            'country_names' => $this->countryNames($report['countries'], $locale->getLocale()),
            'generated_at' => new \DateTimeImmutable((string) $report['generated_at']),
        ]);
    }

    /** CSV of one block: the same period, comparison and currency as the page (taken from the same parameters). */
    public function export($section)
    {
        $section = (string) $section;

        if (!in_array($section, AnalyticsExport::SECTIONS, true)) {
            $this->notFound();

            return;
        }

        [$period, $compare, $currency] = $this->params();
        $service = $this->service();
        $translator = $this->make('translator');
        $locale = $this->make('locale');
        $rows = AnalyticsExport::rows($section, $service->report($period, $compare, $currency), $service->lowStock(), fn (string $key): string => $translator->trans($key), $locale->getLocale(), $currency);

        if ($rows === null) {
            $this->notFound();

            return;
        }

        $name = 'analytics-' . str_replace('_', '-', $section) . '-' . $period->from->format('Ymd') . '-' . $period->to->format('Ymd') . '-' . $currency . '.csv';

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        echo AnalyticsExport::csv($rows);
    }

    /**
     * The checked parameters of the request.
     *
     * @return array{0:AnalyticsPeriod,1:bool,2:string,3:string[],4:array<string,string>}
     */
    private function params(): array
    {
        $service = $this->service();
        $period = AnalyticsPeriod::resolve($this->request()->query->all(), $service->today());
        $compare = $this->request()->query->string('compare') === '1';
        $choice = $service->currencyChoice($period, $compare, $this->request()->query->nullableString('currency'));
        $query = $period->query() + ($compare ? ['compare' => '1'] : []) + ['currency' => $choice['current']];

        return [$period, $compare, $choice['current'], $choice['available'], $query];
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @return array<string,string> ISO code => name in the language of the page
     */
    private function countryNames(array $rows, string $locale): array
    {
        $names = [];

        foreach ($rows as $row) {
            if (is_string($row['key'] ?? null) && !$row['other']) {
                $names[$row['key']] = \App\Support\CountryNames::name($row['key'], $locale);
            }
        }

        return $names;
    }

    private function service(): AnalyticsService
    {
        return $this->make(AnalyticsService::class);
    }
}
