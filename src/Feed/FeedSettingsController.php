<?php

declare(strict_types=1);

namespace App\Feed;

use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Http\Session;

/**
 * The POST actions of the settings block of an integration (Hotline, Google Merchant, Prom) on Settings → Integrations.
 * They are CSRF-checked by the framework and sit behind the "admin" middleware; every action returns to the block of the plugin.
 */
abstract class FeedSettingsController extends BaseController
{
    /** Where to return: the address of the block of the plugin. */
    abstract protected function settingsUrl(): string;

    /**
     * The end of "Save": a success message, or the errors (and the typed values) kept in the session for the form.
     *
     * @param array{saved:bool,errors:array<string,string>} $result
     * @param string $formKey key of $_SESSION where the form finds the errors
     * @param string $savedKey translation key of the success message
     * @param bool $keepValues keep the typed values too (the form shows them again)
     */
    protected function finishSave(array $result, string $formKey, string $savedKey, bool $keepValues = true): void
    {
        Session::start();

        if ($result['saved']) {
            unset($_SESSION[$formKey]);
            Flash::add('success', $savedKey);
        } else {
            $_SESSION[$formKey] = ['errors' => $result['errors']] + ($keepValues ? ['values' => $this->request()->post->all()] : []);
            Flash::add('error', (string) reset($result['errors']));
        }

        $this->redirect($this->settingsUrl());
    }

    /**
     * "Build the feed now". A message of the plugin ("<prefix>.xxx") is shown as it is, anything else only as a general
     * failure (the details go to the log, a visitor-safe text is all the admin needs).
     *
     * @param object $feed the FeedService of the plugin (has build())
     * @param string $prefix translation prefix of the plugin, e.g. "gmc"
     * @param string $name name of the integration for the log
     */
    protected function buildFeed(object $feed, string $prefix, string $name): void
    {
        try {
            $feed->build();
            Flash::add('success', $prefix . '.feed_built');
        } catch (\RuntimeException $e) {
            $own = str_starts_with($e->getMessage(), $prefix . '.');
            Flash::add('error', $own ? $e->getMessage() : $prefix . '.feed_err_failed');

            if (!$own) {
                error_log($name . ' feed failed: ' . $e->getMessage());
            }
        } catch (\Throwable $e) {
            error_log($name . ' feed failed: ' . $e->getMessage());
            Flash::add('error', $prefix . '.feed_err_failed');
        }

        $this->redirect($this->settingsUrl());
    }
}
