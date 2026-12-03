<?php

namespace App\Admin\Controllers;

use App\Cart\CartRepository;
use App\Maintenance\DatabaseBackup;
use App\Maintenance\LogCleaner;
use App\Maintenance\TableOptimizer;
use App\Services\CacheClearService;
use CoreCommerce\Controllers\BaseController;

/**
 * The "System actions" block of the System page. Every action works two ways: with JavaScript it answers JSON (the page shows the
 * result and a progress bar), without it the answer is stored in the session and the page is shown again.
 */
class MaintenanceController extends BaseController
{
    private const SESSION_RESULT = 'maintenance_result';
    private const SESSION_OPTIMIZE = 'maintenance_optimize';
    public const CART_DAYS_DEFAULT = 90;

    public function cache()
    {
        $result = $this->make(CacheClearService::class)->clear();

        $this->respond($result['app'], $result['app'] ? 'maint_cache_done' : 'error_cache_clear_failed');
    }

    public function logs()
    {
        $r = (new LogCleaner(STORAGE_PATH . DIRECTORY_SEPARATOR . 'logs'))->clear();

        $this->respond(true, 'maint_logs_done', ['files' => $r['files'], 'size' => $this->size($r['bytes'])]);
    }

    public function carts()
    {
        $days = max(1, min($this->request()->post->toInt('days', self::CART_DAYS_DEFAULT), 3650));
        $deleted = $this->make(CartRepository::class)->prune($days);

        $this->respond(true, 'maint_carts_done', ['count' => $deleted, 'days' => $days]);
    }

    public function backup()
    {
        try {
            $r = $this->backupService()->create();
        } catch (\Throwable $e) {
            error_log('Backup failed: ' . $e->getMessage());
            $this->respond(false, str_starts_with($e->getMessage(), 'maint_error_') ? $e->getMessage() : 'maint_error_backup', [], 500);
        }

        $this->respond(true, 'maint_backup_done', ['file' => $r['file'], 'size' => $this->size($r['bytes']), 'tables' => $r['tables']], 200, ['download' => '/admin/system/backup/download?file=' . rawurlencode($r['file'])]);
    }

    /** GET ?file=name: the file goes to the browser (a query, not a path: a ".sql" address is taken for a static file by some servers). The name is checked against a strict pattern and the folder. */
    public function download()
    {
        $path = $this->backupService()->path($this->request()->query->string('file'));

        if ($path === null) {
            http_response_code(404);
            echo '404';
            exit;
        }

        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . basename($path) . '"');
        header('Content-Length: ' . filesize($path));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        readfile($path);
        exit;
    }

    /** Step 1 of the optimization: the list of tables and the size now. */
    public function optimizePlan()
    {
        $this->optimizer()->analyzeAll();
        $tables = $this->optimizer()->tables();
        $_SESSION[self::SESSION_OPTIMIZE] = ['before' => array_sum(array_column($tables, 'size')), 'at' => time()];

        $this->json(['ok' => true, 'tables' => array_column($tables, 'name')]);
    }

    /** Step 2 (once per table): the progress bar moves after each answer. */
    public function optimizeStep()
    {
        $table = $this->request()->post->string('table');

        try {
            $r = $this->optimizer()->optimize($table);
        } catch (\InvalidArgumentException) {
            $this->json(['ok' => false, 'message' => $this->t('maint_error_table')], 422);
            return;
        } catch (\Throwable $e) {
            error_log('Optimize failed for ' . $table . ': ' . $e->getMessage());
            $this->json(['ok' => false, 'message' => $this->t('maint_error_optimize')], 500);
            return;
        }

        $this->json(['ok' => true, 'table' => $r['table'], 'optimized' => $r['ok']]);
    }

    /** Step 3: the size now against the size at the start. */
    public function optimizeFinish()
    {
        $this->json(['ok' => true] + $this->optimizeReport($this->request()->post->toInt('failed')));
    }

    /** Without JavaScript: all tables in one request. */
    public function optimize()
    {
        $optimizer = $this->optimizer();
        $optimizer->analyzeAll();
        $_SESSION[self::SESSION_OPTIMIZE] = ['before' => $optimizer->totalSize(), 'at' => time()];
        $failed = 0;
        @set_time_limit(0);

        foreach (array_column($optimizer->tables(), 'name') as $table) {
            try {
                $failed += $optimizer->optimize($table)['ok'] ? 0 : 1;
            } catch (\Throwable $e) {
                error_log('Optimize failed for ' . $table . ': ' . $e->getMessage());
                $failed++;
            }
        }

        $report = $this->optimizeReport($failed);
        $this->respond($report['failed'] === 0, $report['key'], $report['params']);
    }

    /** @return array{key:string,params:array<string,mixed>,message:string,failed:int,freed:int} */
    private function optimizeReport(int $failed): array
    {
        $saved = $_SESSION[self::SESSION_OPTIMIZE] ?? null;
        unset($_SESSION[self::SESSION_OPTIMIZE]);
        $freed = is_array($saved) ? max(0, (int) $saved['before'] - $this->optimizer()->totalSize()) : 0;
        $failed = max(0, $failed);
        $key = $failed > 0 ? 'maint_optimize_partial' : ($freed > 0 ? 'maint_optimize_done' : 'maint_optimize_nothing');
        $params = ['mb' => number_format($freed / 1048576, 2, '.', ''), 'failed' => $failed];

        return ['key' => $key, 'params' => $params, 'message' => $this->t($key, $params), 'failed' => $failed, 'freed' => $freed];
    }

    /** @param array<string,mixed> $params @param array<string,mixed> $extra */
    private function respond(bool $ok, string $key, array $params = [], int $status = 200, array $extra = []): void
    {
        if ($this->request()->header('X-Requested-With') === 'XMLHttpRequest') {
            $this->json(['ok' => $ok, 'message' => $this->t($key, $params)] + $extra, $status);
            return;
        }

        $_SESSION[self::SESSION_RESULT] = ['ok' => $ok, 'key' => $key, 'params' => $params] + $extra;
        $this->redirect('/admin/system#system-actions');
    }

    /** Result of the last action without JavaScript; shown once by the System page. */
    public static function pullResult(): ?array
    {
        $result = $_SESSION[self::SESSION_RESULT] ?? null;
        unset($_SESSION[self::SESSION_RESULT]);

        return is_array($result) ? $result : null;
    }

    private function t(string $key, array $params = []): string
    {
        return (string) $this->make('translator')->trans($key, $params);
    }

    private function size(int $bytes): string
    {
        return $bytes >= 1048576
            ? $this->t('maint_size_mb', ['n' => number_format($bytes / 1048576, 2, '.', '')])
            : $this->t('maint_size_kb', ['n' => number_format($bytes / 1024, 1, '.', '')]);
    }

    private function optimizer(): TableOptimizer
    {
        return new TableOptimizer();
    }

    private function backupService(): DatabaseBackup
    {
        return new DatabaseBackup(STORAGE_PATH . DIRECTORY_SEPARATOR . 'backups');
    }
}
