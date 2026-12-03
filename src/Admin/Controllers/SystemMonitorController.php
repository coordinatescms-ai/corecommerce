<?php

namespace App\Admin\Controllers;

use App\Monitoring\LogViewer;
use App\Monitoring\LoginMonitor;
use CoreCommerce\Controllers\BaseController;

/** System page: the log viewer (modal) and the "Login monitoring" block. Read-only, JSON answers. */
class SystemMonitorController extends BaseController
{
    /** GET /admin/system/logs?file=&lines=&q= : the list of files and, when a file is given (or exists), its last lines. */
    public function logs()
    {
        $viewer = new LogViewer(STORAGE_PATH . DIRECTORY_SEPARATOR . 'logs');
        $files = $viewer->files();
        $name = $this->request()->query->string('file', $files[0]['name'] ?? '');
        $lines = $this->request()->query->toInt('lines', 200);
        $query = $this->request()->query->string('q');
        $content = $name === '' ? null : $viewer->read($name, $lines, $query);

        if ($name !== '' && $content === null) {
            $this->json(['ok' => false, 'message' => $this->make('translator')->trans('logs_error_file')], 404);

            return;
        }

        $zone = new \DateTimeZone(date_default_timezone_get());
        $locale = $this->make('locale');

        $this->json([
            'ok' => true,
            'files' => array_map(static fn (array $f): array => [
                'name' => $f['name'],
                'size' => $f['size'],
                'time' => $locale->formatDateTime((new \DateTimeImmutable('@' . $f['mtime']))->setTimezone($zone)),
            ], $files),
            'file' => $content['name'] ?? '',
            'size' => $content['size'] ?? 0,
            'truncated' => $content['truncated'] ?? false,
            'lines' => $content['lines'] ?? [],
            'line_choices' => LogViewer::LINE_CHOICES,
        ]);
    }

    /** GET /admin/system/login-monitor : the data of the block (also used by its refresh). */
    public function loginMonitor()
    {
        $this->json(['ok' => true] + self::present($this->make(LoginMonitor::class)->summary(), $this->make('locale')));
    }

    /** Adds ready-to-show times to the summary. */
    public static function present(array $summary, $locale): array
    {
        $zone = new \DateTimeZone(date_default_timezone_get());

        foreach ($summary['recent'] as &$row) {
            $row['time'] = $locale->formatDateTime((new \DateTimeImmutable('@' . $row['ts']))->setTimezone($zone), 'H:i:s');
        }

        unset($row);

        return $summary;
    }
}
