<?php

namespace App\Admin\Controllers;

use App\Themes\ThemeCatalog;
use App\Themes\ThemeInstaller;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

final class ThemeController extends BaseController
{
    public function index(): void
    {
        $this->page();
    }

    public function upload(): void
    {
        $file = $this->request()->files->get('theme');
        $error = null;

        if (!is_array($file) || !isset($file['error']) || is_array($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
            $error = ['error_theme_upload_missing', []];
        } elseif ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE || (int) ($file['size'] ?? 0) > ThemeInstaller::MAX_UPLOAD) {
            $error = ['error_theme_upload_size', ['size' => $this->maxMb()]];
        } elseif ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
            $error = ['error_theme_upload_failed', []];
        } elseif (strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION)) !== 'zip') {
            $error = ['error_theme_zip_invalid', []];
        }

        if ($error === null) {
            $result = $this->make(ThemeInstaller::class)->install((string) $file['tmp_name']);

            if ($result['ok']) {
                Flash::add('success', 'flash_theme_installed');
                $this->redirect('/admin/themes');

                return;
            }

            $error = [$result['error'], $result['params'] ?? []];
        }

        http_response_code(422);
        $this->page(['key' => $error[0], 'params' => $error[1]]);
    }

    public function activate(string $slug): void
    {
        $this->clearPreviewCookie();

        if (!$this->catalog()->activate((string) $slug)) {
            Flash::add('error', 'error_theme_not_found');
        } else {
            Flash::add('success', 'flash_theme_activated');
        }

        $this->redirect('/admin/themes');
    }

    public function preview(string $slug): void
    {
        $theme = $this->catalog()->find((string) $slug);

        if ($theme === null) {
            Flash::add('error', 'error_theme_not_found');
            $this->redirect('/admin/themes');

            return;
        }

        $key = (string) $this->make('app')->getConfig('app.key');

        if ($key === '') {
            Flash::add('error', 'error_theme_preview_key');
            $this->redirect('/admin/themes');

            return;
        }

        $this->setPreviewCookie($slug, $key);
        $this->redirect('/');
    }

    public function stopPreview(): void
    {
        $this->clearPreviewCookie();
        $this->redirect('/');
    }

    public function edit(string $slug): void
    {
        $theme = $this->catalog()->find((string) $slug);

        if ($theme === null) {
            Flash::add('error', 'error_theme_not_found');
            $this->redirect('/admin/themes');

            return;
        }

        $this->editPage($theme);
    }

    public function update(string $slug): void
    {
        $result = $this->catalog()->updateDetails((string) $slug, $this->request()->post->all());

        if (!$result['ok']) {
            $theme = $this->catalog()->find((string) $slug);

            if ($theme === null) {
                Flash::add('error', 'error_theme_not_found');
                $this->redirect('/admin/themes');

                return;
            }

            http_response_code(422);
            $this->editPage($theme, $result['values'] ?? [], $result['errors'] ?? [], $result['error']);

            return;
        }

        Flash::add('success', 'flash_theme_details_saved');
        $this->redirect('/admin/themes/' . rawurlencode((string) $slug) . '/edit');
    }

    public function saveSettings(string $slug): void
    {
        $result = $this->catalog()->saveOptions((string) $slug, $this->request()->post->array('options'));
        $theme = $this->catalog()->find((string) $slug);

        if ($theme === null) {
            Flash::add('error', 'error_theme_not_found');
            $this->redirect('/admin/themes');

            return;
        }

        if (!$result['ok']) {
            http_response_code(422);
            $this->editPage($theme, [], $result['errors'] ?? [], $result['error'], $result['values'] ?? []);

            return;
        }

        Flash::add('success', 'flash_theme_settings_saved');
        $this->redirect('/admin/themes/' . rawurlencode((string) $slug) . '/edit#theme-options');
    }

    public function destroy(string $slug): void
    {
        $result = $this->catalog()->delete((string) $slug);
        Flash::add($result['ok'] ? 'success' : 'error', $result['ok'] ? 'flash_theme_deleted' : $result['error']);
        $this->redirect('/admin/themes');
    }

    private function page(?array $uploadError = null): void
    {
        $catalog = $this->catalog();
        $active = $catalog->activeSlug();
        $themes = [];

        foreach ($catalog->all() as $theme) {
            $theme['active'] = $theme['slug'] === $active;
            $theme['protected'] = $theme['slug'] === 'default';
            $theme['has_children'] = false;
            $themes[$theme['slug']] = $theme;
        }

        foreach ($themes as $slug => $theme) {
            $parent = $theme['parent'] ?? null;

            if ($parent !== null && isset($themes[$parent])) {
                $themes[$parent]['has_children'] = true;
                $themes[$slug]['parent_name'] = $themes[$parent]['name'];
            }
        }

        $this->view('admin/themes/index', [
            'user' => Auth::user(),
            'themes' => array_values($themes),
            'active_theme' => $active,
            'upload_error' => $uploadError,
            'max_mb' => $this->maxMb(),
            'zip_available' => class_exists(\ZipArchive::class),
        ]);
    }

    private function editPage(array $theme, array $detailsValues = [], array $detailsErrors = [], ?string $detailsError = null, array $optionValues = [], array $optionErrors = []): void
    {
        $catalog = $this->catalog();
        $parents = [];

        foreach ($catalog->all() as $candidate) {
            if ($candidate['slug'] !== $theme['slug']) {
                $parents[] = ['slug' => $candidate['slug'], 'name' => $candidate['name']];
            }
        }

        $theme['form_values'] = array_merge([
            'name' => $theme['name'],
            'description' => $theme['description'],
            'parent' => $theme['parent'] ?? '',
        ], $detailsValues);
        $theme['option_values'] = array_merge($theme['values'], $optionValues);

        $this->view('admin/themes/edit', [
            'user' => Auth::user(),
            'theme' => $theme,
            'parents' => $parents,
            'details_errors' => $detailsErrors,
            'details_error' => $detailsError,
            'option_errors' => $optionErrors,
        ]);
    }

    private function catalog(): ThemeCatalog
    {
        return $this->make(ThemeCatalog::class);
    }

    private function clearPreviewCookie(): void
    {
        setcookie('cc_theme_preview', '', [
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        unset($_COOKIE['cc_theme_preview']);
    }

    private function setPreviewCookie(string $slug, string $key): void
    {
        $value = $slug . '.' . hash_hmac('sha256', $slug, $key);
        setcookie('cc_theme_preview', $value, [
            'expires' => time() + 3600,
            'path' => '/',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE['cc_theme_preview'] = $value;
    }

    private function maxMb(): int
    {
        $toBytes = static function (string $value): int {
            $number = (int) $value;

            return match (strtolower(substr(trim($value), -1))) {
                'g' => $number * 1073741824,
                'm' => $number * 1048576,
                'k' => $number * 1024,
                default => $number,
            };
        };
        $limits = [ThemeInstaller::MAX_UPLOAD];

        foreach (['upload_max_filesize', 'post_max_size'] as $ini) {
            $bytes = $toBytes((string) ini_get($ini));

            if ($bytes > 0) {
                $limits[] = $bytes;
            }
        }

        return max(1, intdiv(min($limits), 1048576));
    }
}
