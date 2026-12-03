<?php

namespace App\Admin\Controllers;

use App\Plugins\CoreVersion;
use App\Update\TrustedKeys;
use App\Update\UpdateChecker;
use App\Update\UpdateInstaller;
use App\Update\UpdateLog;
use App\Update\UpdatePreparer;
use App\Update\UpdateSettings;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

/** Admin → Settings → Updates: the installed version, where updates come from (set in the configuration), and the check for a newer version. */
class UpdatesController extends BaseController
{
    public function index()
    {
        $this->page();
    }

    public function check()
    {
        $result = $this->make(UpdateChecker::class)->check();

        if (!$result['ok']) {
            Flash::add('error', $result['error']);
        } else {
            Flash::add('success', $result['available'] === null ? 'flash_updates_latest' : 'flash_updates_available');
        }

        $this->redirect('/admin/settings/updates');
    }

    /** Downloads the package of the release found by the last check and verifies it (nothing is installed). */
    public function prepare()
    {
        $result = $this->make(UpdatePreparer::class)->prepare();

        if ($result['ok']) {
            Flash::add('success', 'flash_updates_prepared');
        } else {
            Flash::add('error', $result['error']);
        }

        $this->redirect('/admin/settings/updates');
    }

    public function discard()
    {
        $this->make(UpdatePreparer::class)->discard();
        Flash::add('success', 'flash_updates_discarded');
        $this->redirect('/admin/settings/updates');
    }

    /** Phase 1 of the update: runs the OLD code, so everything this request needs later is loaded before the first file is replaced. */
    public function install()
    {
        class_exists(Flash::class);
        $result = $this->make(UpdateInstaller::class)->install();

        if ($result['ok']) {
            Flash::add('success', 'flash_updates_installed');
        } else {
            Flash::add('error', $result['error']);
        }

        $this->redirect('/admin/settings/updates');
    }

    /** Phase 2, in a new request (the new code): database migrations, cache, the record in the history. */
    public function finish()
    {
        $result = $this->make(UpdateInstaller::class)->finish();

        if ($result['ok']) {
            Flash::add('success', 'flash_updates_finished');
        } else {
            Flash::add('error', $result['error']);
        }

        $this->redirect('/admin/settings/updates');
    }

    public function rollback()
    {
        $result = $this->make(UpdateInstaller::class)->rollback();

        if ($result['ok']) {
            Flash::add('success', 'flash_updates_rolled_back');
        } else {
            Flash::add('error', $result['error']);
        }

        $this->redirect('/admin/settings/updates');
    }

    private function page(): void
    {
        $settings = $this->make(UpdateSettings::class);
        $checker = $this->make(UpdateChecker::class);
        $last = $settings->lastCheck();
        $source = $settings->source();
        $local = null;
        $localError = null;

        if ($source === UpdateSettings::SOURCE_LOCAL) {
            $checker->ensureLocalDir();

            try {
                $local = $checker->localPackages();
            } catch (\RuntimeException $e) {
                $localError = $e->getMessage();
            }
        }

        $prepared = $this->make(UpdatePreparer::class)->current();

        if ($prepared !== null) {
            $prepared['verified_at'] = (new \DateTimeImmutable((string) $prepared['verified_at'], new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        }

        $zone = new \DateTimeZone(date_default_timezone_get());
        $log = $this->make(UpdateLog::class)->recent(5);

        foreach ($log as &$row) {
            $row['finished_at'] = (new \DateTimeImmutable((string) $row['finished_at'], new \DateTimeZone('UTC')))->setTimezone($zone);
        }

        unset($row);
        $checkedAt = null;

        if ($last['at'] !== null) {
            $checkedAt = (new \DateTimeImmutable($last['at'], new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        }

        $this->view('admin/settings/updates', [
            'user' => Auth::user(),
            'active_tab' => 'updates',
            'current_version' => CoreVersion::current(),
            'released_at' => CoreVersion::releasedAt(),
            'php_version' => PHP_VERSION,
            'extensions' => ['zip' => class_exists(\ZipArchive::class), 'curl' => function_exists('curl_init'), 'sodium' => function_exists('sodium_crypto_sign_verify_detached')],
            'source' => $source,
            'config_problem' => $settings->configProblem(),
            'key_ids' => $this->make(TrustedKeys::class)->ids(),
            'prepared' => $prepared,
            'install' => $this->make(UpdateInstaller::class)->state(),
            'log' => $log,
            'server_url' => $settings->serverUrl(),
            'last' => $last,
            'checked_at' => $checkedAt,
            'changelog' => $last['available'] !== null ? $this->changelog($last['available']['changelog'] ?? []) : [],
            'local' => $local,
            'local_error' => $localError,
            'local_dir' => 'storage/local_updates',
        ]);
    }

    /** Lines of the release notes in the language of the page, then English, then whatever the release has. @return list<string> */
    private function changelog(array $changelog): array
    {
        $locale = $this->make('locale')->getLocale();

        foreach ([$locale, 'en'] as $code) {
            if (!empty($changelog[$code]) && is_array($changelog[$code])) {
                return array_values(array_filter($changelog[$code], 'is_string'));
            }
        }

        foreach ($changelog as $lines) {
            if (!empty($lines) && is_array($lines)) {
                return array_values(array_filter($lines, 'is_string'));
            }
        }

        return [];
    }
}
