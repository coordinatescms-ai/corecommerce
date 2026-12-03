<?php

namespace App\Admin\Controllers;

use App\Database\Migrations\MigrationRunner;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

/** Admin → Migrations: shows the SQL migrations of the shop, runs them and remembers which are done. */
class MigrationController extends BaseController
{
    public function index()
    {
        $items = $this->runner()->items();
        $count = fn (string $status): int => count(array_filter($items, fn (array $i): bool => $i['status'] === $status));

        $this->view('admin/migrations/index', [
            'user' => Auth::user(),
            'items' => $items,
            'total' => count($items),
            'applied' => $count('applied'),
            'pending' => $count('pending'),
            'failed' => $count('failed'),
            'missing' => $count('missing'),
            // Nothing is recorded yet: the shop was updated by hand until now, so the administrator chooses what to do.
            'fresh' => $items !== [] && $count('applied') + $count('failed') + $count('missing') === 0,
        ]);
    }

    public function show($key)
    {
        $sources = is_string($key) ? $this->runner()->sources($key) : null;

        if ($sources === null) {
            $this->notFound();
        }

        $this->view('admin/migrations/show', ['user' => Auth::user(), 'key' => $key, 'sources' => $sources]);
    }

    public function apply($key)
    {
        $result = $this->runner()->apply((string) $key);
        $this->finish($result['ok'], $result['error'], 'flash_migr_applied', 'migr_error_failed');
    }

    public function applyAll()
    {
        $this->longRun();
        $result = $this->runner()->applyAll();

        if ($result['failed'] !== null) {
            Flash::add('error', $result['error'] ?? 'migr_error_failed');
        } else {
            Flash::add('success', $result['done'] > 0 ? 'flash_migr_applied_all' : 'flash_migr_nothing');
        }

        $this->redirect('/admin/migrations');
    }

    public function mark($key)
    {
        $this->finish($this->runner()->markApplied((string) $key), 'migr_error_unknown', 'flash_migr_marked', 'migr_error_unknown');
    }

    public function markAll()
    {
        Flash::add('success', $this->runner()->markAll() > 0 ? 'flash_migr_marked_all' : 'flash_migr_nothing');
        $this->redirect('/admin/migrations');
    }

    public function rollback($key)
    {
        $confirm = mb_substr($this->request()->post->string('confirm'), 0, 100);
        $this->longRun();
        $result = $this->runner()->rollback((string) $key, $confirm);
        $this->finish($result['ok'], $result['error'], 'flash_migr_rolled_back', 'migr_error_rollback_failed');
    }

    private function finish(bool $ok, ?string $error, string $success, string $fallback): void
    {
        Flash::add($ok ? 'success' : 'error', $ok ? $success : ($error ?? $fallback));
        $this->redirect('/admin/migrations');
    }

    private function longRun(): void
    {
        @set_time_limit(300);
        ignore_user_abort(true);
    }

    private function runner(): MigrationRunner
    {
        return MigrationRunner::default();
    }
}
