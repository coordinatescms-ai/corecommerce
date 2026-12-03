<?php

namespace App\Admin\Controllers;

use App\Cron\CronTaskService;
use App\Cron\SchedulePreset;
use App\Security\TransportSecurity;
use App\Services\CurrencyManagementService;
use App\Support\CurrencyCatalog;
use App\Support\CurrencyFormat;
use App\Services\MailSettingsService;
use App\Services\Mailer;
use App\Services\SecuritySettingsService;
use App\Services\StoreStatusService;
use App\Services\SystemInfoService;
use App\Support\StoreMode;
use App\Services\UserService;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;
use CoreCommerce\Core\Http\Session;

/** "System" section of the admin panel. Blocks are added step by step; for now: Security and SSL. */
class SystemController extends BaseController
{
    public function index()
    {
        $this->page($this->security()->formValues());
    }

    public function saveSecurity()
    {
        $result = $this->security()->save($this->request()->post->all(), $this->transport());

        if (!$result['saved']) {
            http_response_code(422);
            $this->page($result['values'], $result['errors']);

            return;
        }

        Flash::add('success', 'flash_security_saved');
        $this->redirect('/admin/system#system-security');
    }

    /** "Store status" card: development / release / maintenance. */
    public function saveStatus()
    {
        $error = $this->make(StoreStatusService::class)->save($this->request()->post->get('status'));

        Flash::add($error === null ? 'success' : 'error', $error ?? 'flash_store_status_saved');
        $this->redirect('/admin/system#system-status');
    }

    /**
     * "Mail Settings" card: sends a test message. The checkbox decides where the settings come from: the database (Settings → General) or .env.
     * Nothing falls back silently, so the test shows exactly what is wrong with the chosen place.
     */
    public function testMail()
    {
        $settings = $this->make(MailSettingsService::class);
        $to = strtolower(trim($this->request()->post->string('test_to')));
        $useDatabase = $this->request()->post->string('test_use_db') === '1';
        $now = time();

        Session::start();

        $last = (int) ($_SESSION['mail_test_at'] ?? 0);

        if (UserService::emailError($to) !== null) {
            http_response_code(422);
            $this->page($this->security()->formValues(), [], [], ['values' => ['test_to' => $to, 'test_use_db' => $useDatabase], 'errors' => ['test_to' => $to === '' ? 'error_mail_test_required' : 'error_email_invalid']]);

            return;
        }

        if ($now - $last < 5) {
            $_SESSION['mail_test_result'] = ['ok' => false, 'message' => 'error_mail_test_wait', 'params' => []];
            $this->redirect('/admin/system#system-mail');
        }

        $_SESSION['mail_test_at'] = $now;
        $settings->saveTest($to, $useDatabase);
        $translator = $this->make('translator');
        $result = $this->make(Mailer::class)->send(
            $to,
            $translator->trans('mail_test_subject'),
            $translator->trans('mail_test_body', ['store' => (string) $this->make(\App\Support\StoreInfo::class)->getName(), 'time' => date('Y-m-d H:i:s')]),
            null,
            $useDatabase ? MailSettingsService::SOURCE_DATABASE : MailSettingsService::SOURCE_ENV,
            true,
            \App\Mail\MailTemplateCatalog::TEST,
            ['store' => (string) $this->make(\App\Support\StoreInfo::class)->getName(), 'time' => date('Y-m-d H:i:s')]
        );

        $source = $translator->trans('mail_source_' . ($result['source'] ?? 'env'));
        $known = !$result['ok'] && str_starts_with((string) $result['error'], 'error_mail_');

        // The answer is shown inside the card, once (the flash messages carry no parameters).
        $_SESSION['mail_test_result'] = $result['ok']
            ? ['ok' => true, 'message' => 'mail_test_ok', 'params' => ['email' => $to, 'source' => $source, 'via' => (string) $result['via']]]
            : ['ok' => false, 'message' => $known ? (string) $result['error'] : 'mail_test_failed', 'params' => ['error' => $known ? '' : (string) $result['error'], 'source' => $source, 'via' => (string) $result['via']]];

        $this->redirect('/admin/system#system-mail');
    }

    /** "Sitemap XML": builds the files now (the same work the cron task does on schedule). */
    public function generateSitemap()
    {
        $this->startSession();

        try {
            $report = $this->make(\App\Seo\Sitemap\SitemapService::class)->generate();
            $_SESSION['sitemap_result'] = ['ok' => true, 'message' => 'sitemap_generated', 'params' => ['urls' => $report['urls'], 'files' => count($report['files'])]];
        } catch (\Throwable $e) {
            $known = str_starts_with($e->getMessage(), 'sitemap_error_');
            $_SESSION['sitemap_result'] = ['ok' => false, 'message' => $known ? $e->getMessage() : 'sitemap_error_failed', 'params' => ['error' => $known ? '' : $e->getMessage()]];
        }

        $this->redirect('/admin/system#system-sitemap');
    }

    /** "Check sitemap": reads the files on disk and reports problems. */
    public function checkSitemap()
    {
        $this->startSession();
        $_SESSION['sitemap_check'] = $this->make(\App\Seo\Sitemap\SitemapService::class)->check();
        $this->redirect('/admin/system#system-sitemap');
    }

    private function startSession(): void
    {
        Session::start();
    }

    /** @return array{result: ?array, check: ?array} shown once, then forgotten */
    private function pullSitemap(): array
    {
        $this->startSession();
        $out = ['result' => $_SESSION['sitemap_result'] ?? null, 'check' => $_SESSION['sitemap_check'] ?? null];
        unset($_SESSION['sitemap_result'], $_SESSION['sitemap_check']);

        return $out;
    }

    /** "Cron tasks": adds a task (the modal "New cron task"). */
    public function createCron()
    {
        $this->storeCron(null);
    }

    public function updateCron($code)
    {
        $this->storeCron((string) $code);
    }

    private function storeCron(?string $code): void
    {
        $translator = $this->make('translator');
        $result = $this->cron()->save($code, $this->request()->post->all(), fn (string $key): string => $translator->trans($key));

        if (!$result['saved']) {
            http_response_code(422);
            $this->page($this->security()->formValues(), [], [], [], ['mode' => $code === null ? 'add' : 'edit', 'values' => $result['values'], 'errors' => $result['errors']]);

            return;
        }

        Flash::add('success', $code === null ? 'flash_cron_added' : 'flash_cron_saved');
        $this->redirect('/admin/system#system-cron');
    }

    public function deleteCron($code)
    {
        $error = $this->cron()->delete((string) $code);

        Flash::add($error === null ? 'success' : 'error', $error ?? 'flash_cron_deleted');
        $this->redirect('/admin/system#system-cron');
    }

    public function toggleCron($code)
    {
        $error = $this->cron()->toggle((string) $code);

        Flash::add($error === null ? 'success' : 'error', $error ?? 'flash_cron_toggled');
        $this->redirect('/admin/system#system-cron');
    }

    /** "Run now": the cron manager starts the task on its next tick (the web request never runs it itself). */
    public function runCron($code)
    {
        $error = $this->cron()->requestRun((string) $code);

        Flash::add($error === null ? 'success' : 'error', $error ?? 'flash_cron_run_requested');
        $this->redirect('/admin/system#system-cron');
    }

    /** The log of one task as JSON for the modal "Log" (the page fills it with textContent). */
    public function cronRuns($code)
    {
        $runs = $this->cron()->history((string) $code);

        if ($runs === null) {
            $this->json(['error' => 'not_found'], 404);

            return;
        }

        $locale = $this->make('locale');
        $this->json(['runs' => array_map(fn (array $r): array => [
            'started' => $r['started'] ? $locale->formatDateTime($r['started']) : '',
            'duration' => $r['duration_ms'] !== null ? round($r['duration_ms'] / 1000, 1) : null,
            'status' => $r['status'],
            'exit_code' => $r['exit_code'],
            'trigger' => $r['trigger'],
            'output' => $r['output'],
        ], $runs)]);
    }

    /** Adds a currency (the modal "Add currency"). */
    public function createCurrency()
    {
        $this->storeCurrency(null);
    }

    /** Edits a currency (the modal "Edit currency"). */
    public function updateCurrency($code)
    {
        $this->storeCurrency((string) $code);
    }

    public function deleteCurrency($code)
    {
        $error = $this->currencyManager()->delete((string) $code);

        Flash::add($error === null ? 'success' : 'error', $error ?? 'flash_currency_deleted');
        $this->redirect('/admin/system#system-currencies');
    }

    private function storeCurrency(?string $code): void
    {
        $result = $this->currencyManager()->save($code, $this->request()->post->all());

        if (!$result['saved']) {
            http_response_code(422);
            $this->page($this->security()->formValues(), [], [
                'mode' => $code === null ? 'add' : 'edit',
                'values' => $result['values'],
                'errors' => $result['errors'],
                'params' => $result['params'],
            ]);

            return;
        }

        Flash::add('success', $code === null ? 'flash_currency_added' : 'flash_currency_updated');
        $this->redirect('/admin/system#system-currencies');
    }

    private function currencyManager(): CurrencyManagementService
    {
        return $this->make(CurrencyManagementService::class);
    }

    private function page(array $values, array $errors = [], array $currencyForm = [], array $mailForm = [], array $cronForm = []): void
    {
        $translator = $this->make('translator');
        $ages = [];

        foreach (SecuritySettingsService::HSTS_AGES as $seconds => $key) {
            $ages[] = ['value' => $seconds, 'label' => $translator->trans('security_hsts_age_' . $key)];
        }

        $options = fn (array $keys, string $prefix): array => array_map(fn (string $key): array => ['value' => $key, 'label' => $translator->trans($prefix . $key)], $keys);
        $catalog = [];

        foreach (CurrencyCatalog::all() as $code => $currency) {
            $catalog[$code] = $currency;
        }

        $sitemap = $this->make(\App\Seo\Sitemap\SitemapService::class);
        $sitemapOnce = $this->pullSitemap();
        $cron = $this->cron();
        $cronEditing = ($cronForm['mode'] ?? '') === 'edit';

        $this->view('admin/system/index', [
            'login_monitor' => SystemMonitorController::present($this->make(\App\Monitoring\LoginMonitor::class)->summary(), $this->make('locale')),
            'cron_rows' => $this->cronRows($cron->rows()),
            'cron_addable' => $cron->addable(),
            'cron_scripts' => $cron->scripts(),
            'cron_health' => $cron->health(),
            'cron_form' => $cronForm,
            'cron_empty' => $cron->emptyValues(),
            'cron_types' => SchedulePreset::TYPES,
            'cron_weekdays' => range(0, 6),
            'cron_timeout_min' => CronTaskService::TIMEOUT_MIN,
            'cron_timeout_max' => CronTaskService::TIMEOUT_MAX,
            'cron_editing' => $cronEditing,
            'cron_timezone' => date_default_timezone_get(),
            'cron_script' => 'cron_manager.php',
            'cron_php' => PHP_BINARY,
            'cron_path' => BASE_PATH,
            'maintenance_result' => \App\Admin\Controllers\MaintenanceController::pullResult(),
            'maintenance_days' => \App\Admin\Controllers\MaintenanceController::CART_DAYS_DEFAULT,
            'sitemap_report' => $sitemap->lastReport(),
            'sitemap_exists' => $sitemap->exists(),
            'sitemap_result' => $sitemapOnce['result'],
            'sitemap_check' => $sitemapOnce['check'],
            'sitemap_site' => $this->make(\App\Support\StoreInfo::class)->getSiteUrl(),
            'store_status' => $this->make(StoreStatusService::class)->current(),
            'store_modes' => StoreMode::ALL,
            'system_info' => $this->make(SystemInfoService::class)->groups(),
            'currencies' => $this->currencyManager()->all(),
            'currency_form' => $currencyForm,
            'currency_empty' => $this->currencyManager()->emptyValues(),
            'currency_catalog' => $catalog,
            'currency_positions' => $options(CurrencyFormat::POSITIONS, 'currency_position_'),
            'currency_decimals' => $options(array_keys(CurrencyFormat::DECIMALS), 'currency_decimal_'),
            'currency_thousands' => $options(array_keys(CurrencyFormat::THOUSANDS), 'currency_thousands_'),
            'currency_digits' => $options(array_map('strval', range(0, CurrencyFormat::MAX_DECIMALS)), 'currency_digits_'),
            'currency_name_max' => CurrencyManagementService::NAME_MAX,
            'currency_symbol_max' => CurrencyManagementService::SYMBOL_MAX,
            'user' => Auth::user(),
            'mail' => $mailForm['values'] ?? $this->mailTestValues(),
            'mail_errors' => $mailForm['errors'] ?? [],
            'mail_result' => $this->pullMailResult(),
            'security' => $values,
            'security_errors' => $errors,
            'hsts_ages' => $ages,
            'csp_modes' => SecuritySettingsService::CSP_MODES,
            'is_secure' => $this->transport()->isSecure(),
            'is_local' => $this->transport()->isLocalHost(),
            'preload_min_days' => intdiv(SecuritySettingsService::PRELOAD_MIN_AGE, 86400),
        ]);
    }

    /** @return array{ok:bool,message:string,params:array}|null */
    private function pullMailResult(): ?array
    {
        Session::start();

        $result = $_SESSION['mail_test_result'] ?? null;
        unset($_SESSION['mail_test_result']);

        return is_array($result) ? $result : null;
    }

    /** @return array{test_to:string,test_use_db:bool} */
    private function mailTestValues(): array
    {
        $form = $this->make(MailSettingsService::class)->formValues();

        return ['test_to' => $form['test_to'], 'test_use_db' => $form['test_use_db']];
    }

    private function cron(): CronTaskService
    {
        return $this->make(CronTaskService::class);
    }

    /**
     * Puts the readable sentence of the schedule into every row.
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    private function cronRows(array $rows): array
    {
        $translator = $this->make('translator');

        foreach ($rows as &$row) {
            $params = $row['summary']['params'];

            if (isset($params['day_key'])) {
                $params['day'] = $translator->trans($params['day_key']);
                unset($params['day_key']);
            }

            $row['summary_text'] = $translator->trans($row['summary']['key'], $params);
            // the name the admin gave, or the translated name of a ready task
            $row['display_name'] = $row['title'] !== '' ? $row['title'] : $translator->trans($row['title_key']);
            $row['form']['name'] = $row['display_name'];
        }

        return $rows;
    }

    private function security(): SecuritySettingsService
    {
        return $this->make(SecuritySettingsService::class);
    }

    private function transport(): TransportSecurity
    {
        return new TransportSecurity($this->request()->server->all(), (bool) \CoreCommerce\Core\Application::getInstance()->getConfig('security.trust_proxy'));
    }
}
