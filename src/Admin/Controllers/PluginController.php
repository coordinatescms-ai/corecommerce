<?php

namespace App\Admin\Controllers;

use App\Licensing\LicenseService;
use App\Plugins\CoreVersion;
use App\Plugins\ManifestReader;
use App\Plugins\PluginCatalog;
use App\Plugins\PluginInstaller;
use App\Plugins\PluginService;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

/**
 * Plugins page: upload (zip), enable, disable, delete. Everything else a plugin needs (its settings, its methods)
 * lives on the page of what it extends, for example the Delivery tab; the plugin's "settings" button leads there.
 */
class PluginController extends BaseController
{
    public const MAX_UPLOAD = 20971520; // 20 MB

    public function index()
    {
        $this->page();
    }

    public function upload()
    {
        $file = $this->request()->files->get('plugin');
        $error = null;

        if (!is_array($file) || !isset($file['error']) || is_array($file['error'])) {
            $error = ['error_plugin_upload_missing', []];
        } elseif ($file['error'] === UPLOAD_ERR_NO_FILE) {
            $error = ['error_plugin_upload_missing', []];
        } elseif ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE || (int) $file['size'] > self::MAX_UPLOAD) {
            $error = ['error_plugin_upload_size', ['size' => self::maxMb()]];
        } elseif ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            $error = ['error_plugin_upload_failed', []];
        } elseif (strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION)) !== 'zip') {
            $error = ['error_plugin_zip_invalid', []];
        }

        if ($error === null) {
            $result = $this->make(PluginInstaller::class)->install((string) $file['tmp_name']);

            if ($result['ok']) {
                Flash::add('success', $result['updated'] ? 'flash_plugin_updated' : 'flash_plugin_installed');
                $this->redirect('/admin/plugins');

                return;
            }

            $error = [$result['error'], $result['params']];
        }

        http_response_code(422);
        $this->page(['key' => $error[0], 'params' => $error[1]]);
    }

    public function enable($slug)
    {
        $result = $this->make(PluginService::class)->enable((string) $slug);

        Flash::add($result['ok'] ? 'success' : 'error', $result['ok'] ? 'flash_plugin_enabled' : (string) $result['error']);
        $this->redirect('/admin/plugins');
    }

    public function disable($slug)
    {
        $result = $this->make(PluginService::class)->disable((string) $slug);

        Flash::add($result['ok'] ? 'success' : 'error', $result['ok'] ? 'flash_plugin_disabled' : (string) $result['error']);
        $this->redirect('/admin/plugins');
    }

    public function license($slug)
    {
        $slug = (string) $slug;
        $entry = $this->make(PluginCatalog::class)->find($slug);

        if ($entry === null || $entry['manifest'] === null || !$entry['manifest']['paid']) {
            Flash::add('error', 'error_plugin_not_found');
            $this->redirect('/admin/plugins');

            return;
        }

        $result = $this->make(LicenseService::class)->activate($slug, (string) $this->request()->post->string('license_key'));

        Flash::add($result['ok'] ? 'success' : 'error', $result['ok'] ? 'flash_plugin_license_saved' : (string) $result['error']);
        $this->redirect('/admin/plugins');
    }

    public function destroy($slug)
    {
        $result = $this->make(PluginService::class)->delete((string) $slug);

        Flash::add($result['ok'] ? 'success' : 'error', $result['ok'] ? 'flash_plugin_deleted' : (string) $result['error']);
        $this->redirect('/admin/plugins');
    }

    private function page(?array $uploadError = null): void
    {
        $locale = (string) $this->make('translator')->getLocale();
        $plugins = [];

        $licenses = $this->make(LicenseService::class);

        foreach ($this->make(PluginCatalog::class)->all() as $slug => $entry) {
            $m = $entry['manifest'];
            $plugins[] = [
                'slug' => $slug,
                'valid' => $m !== null,
                'error' => $entry['error'],
                'error_params' => $entry['params'],
                'name' => $m !== null ? ManifestReader::localized($m['name'], $locale) : $slug,
                'description' => $m !== null ? ManifestReader::localized($m['description'], $locale) : '',
                'version' => $m['version'] ?? '',
                'requires_core' => $m['requires_core'] ?? '',
                'author' => $m['author'] ?? '',
                'author_url' => $m['author_url'] ?? '',
                'type' => $m['type'] ?? 'other',
                'settings_url' => $m['settings_url'] ?? '',
                'enabled' => $entry['enabled'],
                'compatible' => $entry['compatible'],
                'supported' => $m !== null && in_array($m['type'], PluginService::SUPPORTED_TYPES, true),
                'paid' => $m !== null && $m['paid'],
                'license' => $m !== null && $m['paid'] ? $licenses->info($slug, $m['license_grace_days']) : null,
            ];
        }

        $this->view('admin/plugins/index', [
            'user' => Auth::user(),
            'plugins' => $plugins,
            'core_version' => CoreVersion::current(),
            'upload_error' => $uploadError,
            'max_mb' => self::maxMb(),
            'zip_available' => class_exists(\ZipArchive::class),
            'license_domain' => LicenseService::domainOf((string) \CoreCommerce\Core\Application::getInstance()->getConfig('app.url')),
        ]);
    }

    /** The smaller of our limit and what PHP accepts. */
    private static function maxMb(): int
    {
        $toBytes = function (string $v): int {
            $n = (int) $v;

            return match (strtolower(substr(trim($v), -1))) {
                'g' => $n * 1073741824,
                'm' => $n * 1048576,
                'k' => $n * 1024,
                default => $n,
            };
        };
        $limits = [self::MAX_UPLOAD];

        foreach (['upload_max_filesize', 'post_max_size'] as $ini) {
            $bytes = $toBytes((string) ini_get($ini));

            if ($bytes > 0) {
                $limits[] = $bytes;
            }
        }

        return max(1, intdiv(min($limits), 1048576));
    }
}
