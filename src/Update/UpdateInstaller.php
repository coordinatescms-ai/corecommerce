<?php

namespace App\Update;

use App\Database\Migrations\MigrationRunner;
use App\Maintenance\DatabaseBackup;
use App\Plugins\CoreVersion;
use App\Services\CacheClearService;
use App\Services\StoreStatusService;
use App\Support\StoreMode;

/**
 * "Update the framework": installs the package that UpdatePreparer downloaded and verified. Two phases, in two requests:
 *
 *  1. install()  (the OLD code): verifies the package again, checks the server, puts the shop in maintenance mode, makes a database
 *     dump, unpacks the package into a staging folder (every file checked against the signed manifest), copies every file that will
 *     be replaced or deleted into a backup, then swaps the files (public/index.php last). If anything fails, the files are put back.
 *  2. finish()   (the NEW code): runs the database migrations, clears the caches, records the update, reopens the shop.
 *     If a migration fails the person chooses: repeat it, or roll the files back.
 *
 * Nothing is installed without the package passing PackageVerifier here, in this request: the earlier "download and check" is only
 * a preview. update.lock (UpdateLock) says "an update is in progress" and how far it got; it is never removed after a crash by itself.
 * Never touched: .env, config.php, storage/, uploads, plugins, user themes and modules (UpdatePaths), and files nobody installed.
 */
class UpdateInstaller
{
    private const KEEP_BACKUPS = 3;
    private const MODIFIED_MAX = 50;
    private string $root;

    /** The file the last failed write/delete was about (file and the reason PHP gave), so a failure can be named in the log. */
    private ?string $failedAt = null;

    public function __construct(
        private UpdateSettings $settings,
        private UpdatePreparer $preparer,
        private UpdateStorage $storage,
        private UpdateLock $lock,
        private UpdateInstalled $installed,
        private UpdateLog $log,
        private TrustedKeys $keys,
        private Preflight $preflight,
        private StoreStatusService $status,
        private CacheClearService $cache,
        ?string $root = null,
    ) {
        $this->root = rtrim($root ?? UpdatePaths::root(), '/\\');
    }

    /** What the page shows: the state of an unfinished update, null when none. @return array<string,mixed>|null */
    public function state(): ?array
    {
        $state = $this->lock->read();

        if ($state === null) {
            return null;
        }

        $running = !$this->lock->startRunning();
        $this->lock->stopRunning();

        return $state + ['running' => $running];
    }

    /** Phase 1. @return array{ok:bool,error:?string} */
    public function install(): array
    {
        $problem = $this->settings->configProblem();

        if ($problem !== null) {
            return $this->fail($problem);
        }

        if (!$this->lock->startRunning()) {
            return $this->fail('updates_error_install_busy');
        }

        @set_time_limit(600);
        ignore_user_abort(true);

        try {
            return $this->doInstall();
        } finally {
            $this->lock->stopRunning();
        }
    }

    /** Phase 2 (called by the new code). @return array{ok:bool,error:?string,detail:?string} */
    public function finish(): array
    {
        if (!$this->lock->startRunning()) {
            return $this->fail('updates_error_install_busy');
        }

        @set_time_limit(600);
        ignore_user_abort(true);

        try {
            $state = $this->lock->read();

            if ($state === null || !in_array($state['phase'] ?? '', ['files_applied', 'migrations_failed'], true)) {
                return $this->fail('updates_error_nothing_to_finish');
            }

            $this->resetOpcache();

            if (CoreVersion::current() !== ($state['to'] ?? '')) {
                return $this->fail('updates_error_version_mismatch');
            }

            try {
                $result = MigrationRunner::default()->applyAll();
            } catch (\Throwable $e) {
                $result = ['done' => 0, 'failed' => '-', 'error' => $e->getMessage()];
            }

            if ($result['failed'] !== null) {
                $detail = $result['failed'] . ($result['error'] !== null ? ': ' . $result['error'] : '');
                $state['phase'] = 'migrations_failed';
                $state['error'] = 'updates_error_migration';
                $state['detail'] = mb_substr($detail, 0, 1000);
                $this->lock->write($state);

                return ['ok' => false, 'error' => 'updates_error_migration', 'detail' => $state['detail']];
            }

            $newFiles = $this->readJson($this->backupPath((string) $state['id']) . '/manifest-files.json');

            if (is_array($newFiles)) {
                $this->installed->save((string) $state['to'], $this->cleanFiles($newFiles));
            }

            try {
                $this->cache->clear();
            } catch (\Throwable) {
                // the caches are rebuilt on demand; the update itself is done
            }

            $this->record($state, 'success', null, $result['done']);
            $this->leaveMaintenance($state);
            $this->removeTree($this->stagingPath((string) $state['id']));
            $this->settings->clearPrepared();
            $this->settings->clearAvailable();
            $this->storage->prune();
            $this->pruneBackups();
            $this->lock->release();

            return ['ok' => true, 'error' => null, 'detail' => null];
        } finally {
            $this->lock->stopRunning();
        }
    }

    /** Puts the old files back (after a failed migration, or when the person decides so, or after a crash). @return array{ok:bool,error:?string} */
    public function rollback(): array
    {
        if (!$this->lock->startRunning()) {
            return $this->fail('updates_error_install_busy');
        }

        @set_time_limit(600);
        ignore_user_abort(true);

        try {
            $state = $this->lock->read();

            if ($state === null) {
                return $this->fail('updates_error_nothing_to_finish');
            }

            $id = (string) ($state['id'] ?? '');

            if (!$this->restoreFiles($id)) {
                $state['phase'] = 'rollback_failed';
                $state['error'] = 'updates_error_rollback_failed';
                $this->lock->write($state);

                return $this->fail('updates_error_rollback_failed');
            }

            $this->resetOpcache();
            $this->record($state, 'rolled_back', (string) ($state['detail'] ?? $state['error'] ?? ''), 0);
            $this->leaveMaintenance($state);
            $this->removeTree($this->stagingPath($id));
            $this->settings->clearPrepared();
            $this->storage->prune();
            $this->lock->release();

            return ['ok' => true, 'error' => null];
        } finally {
            $this->lock->stopRunning();
        }
    }

    /** @return array{ok:bool,error:?string} */
    private function doInstall(): array
    {
        $prepared = $this->preparer->current();

        if ($prepared === null) {
            return $this->fail('updates_error_no_prepared');
        }

        if (!($prepared['ok'] ?? false)) {
            return $this->fail('updates_error_preflight');
        }

        $path = $this->storage->packagePath((string) $prepared['file']);

        try {
            if (!is_file($path) || !hash_equals((string) $prepared['sha256'], (string) hash_file('sha256', $path))) {
                throw new \RuntimeException('updates_error_hash');
            }

            // verified again, here and now: what was checked when it was downloaded is only a preview
            $verified = (new PackageVerifier($this->keys->raw()))->verify($path, CoreVersion::current(), PHP_VERSION, null);
        } catch (\RuntimeException $e) {
            return $this->fail($this->key($e));
        }

        $manifest = $verified['manifest'];
        $report = $this->preflight->run($manifest, (string) ($prepared['source'] ?? UpdateSettings::SOURCE_REMOTE));

        if (!$report['ok']) {
            return $this->fail('updates_error_preflight');
        }

        $from = CoreVersion::current();
        $to = (string) $manifest['version'];
        $id = gmdate('Ymd_His') . '_' . $from . '_to_' . $to;
        $state = ['id' => $id, 'from' => $from, 'to' => $to, 'phase' => 'backup', 'started' => time(), 'prev_mode' => null, 'mode_changed' => false, 'db_backup' => null, 'counts' => [], 'modified' => [], 'error' => null, 'detail' => null];

        if (!$this->lock->acquire($state)) {
            return $this->fail('updates_error_install_busy');
        }

        try {
            $this->enterMaintenance($state);
            $state['db_backup'] = $this->backupDatabase();
            $this->lock->write($state);

            $plan = $this->stage($path, $manifest, $id);
            $this->backupFiles($plan, $manifest, $id);

            $state['counts'] = ['new' => count($plan['added']), 'changed' => count($plan['replaced']), 'removed' => count($plan['removed'])];
            $state['modified'] = array_slice($plan['modified'], 0, self::MODIFIED_MAX);
            $state['phase'] = 'applying';
            $this->lock->write($state);

            $this->apply($plan, $this->stagingPath($id));
            $this->verifyApplied($plan, $manifest);
            $this->resetOpcache();

            $state['phase'] = 'files_applied';
            $this->lock->write($state);

            return ['ok' => true, 'error' => null];
        } catch (\Throwable $e) {
            return $this->abort($state, $e);
        }
    }

    /** A failure after the lock was taken: put everything back, open the shop, free the lock. @param array<string,mixed> $state @return array{ok:bool,error:?string} */
    private function abort(array $state, \Throwable $e): array
    {
        $error = $this->key($e);
        $state['error'] = $error;
        $state['detail'] = str_starts_with($e->getMessage(), 'updates_error_') ? $this->failedAt : mb_substr($e->getMessage(), 0, 500);
        $this->writeFailureNote($state, $error);
        $id = (string) $state['id'];

        if (!$this->restoreFiles($id)) {
            $state['phase'] = 'rollback_failed';
            $state['error'] = 'updates_error_rollback_failed';

            try {
                $this->lock->write($state);
            } catch (\Throwable) {
            }

            return $this->fail('updates_error_rollback_failed');
        }

        $this->resetOpcache();

        try {
            $this->record($state, 'failed', $error . ($state['detail'] !== null ? ': ' . $state['detail'] : ''), 0);
        } catch (\Throwable) {
            // the log is not the reason to keep the shop closed
        }

        try {
            $this->leaveMaintenance($state);
        } catch (\Throwable) {
        }

        $this->removeTree($this->stagingPath($id));
        $this->lock->release();

        return $this->fail($error);
    }

    /** Maintenance mode for the visitors during the update (the previous mode is remembered, in the lock first). @param array<string,mixed> $state */
    private function enterMaintenance(array &$state): void
    {
        $current = $this->status->current();

        if ($current === StoreMode::MAINTENANCE) {
            return;
        }

        $state['prev_mode'] = $current;
        $state['mode_changed'] = true;
        $this->lock->write($state);
        $this->status->save(StoreMode::MAINTENANCE);
    }

    /** @param array<string,mixed> $state */
    private function leaveMaintenance(array $state): void
    {
        if (($state['mode_changed'] ?? false) === true && in_array($state['prev_mode'] ?? null, StoreMode::ALL, true)) {
            $this->status->save((string) $state['prev_mode']);
        }
    }

    private function backupDatabase(): string
    {
        try {
            return (new DatabaseBackup(dirname($this->storage->base()) . DIRECTORY_SEPARATOR . 'backups'))->create()['file'];
        } catch (\Throwable) {
            throw new \RuntimeException('updates_error_db_backup');
        }
    }

    /**
     * Unpacks every file that differs from the shop into the staging folder, checking each against the signed manifest.
     *
     * @param array<string,mixed> $manifest
     * @return array{added:list<string>,replaced:list<string>,removed:list<string>,modified:list<string>,unchanged:int}
     */
    private function stage(string $package, array $manifest, string $id): array
    {
        $zip = new \ZipArchive();

        if ($zip->open($package, \ZipArchive::RDONLY) !== true) {
            throw new \RuntimeException('updates_error_zip_invalid');
        }

        $staging = $this->stagingPath($id);
        $plan = ['added' => [], 'replaced' => [], 'removed' => [], 'modified' => [], 'unchanged' => 0];
        $known = $this->installed->read()['files'] ?? [];

        try {
            foreach ($manifest['files'] as $rel => $info) {
                $absolute = $this->abs($rel);
                $exists = file_exists($absolute) || is_link($absolute);
                $current = $exists && !is_link($absolute) && is_file($absolute) ? hash_file('sha256', $absolute) : null;

                if ($current === $info['sha256']) {
                    $plan['unchanged']++;
                    continue;
                }

                $this->extract($zip, $rel, $info, $staging . '/' . $rel);

                if ($exists) {
                    $plan['replaced'][] = $rel;

                    if ($current !== null && isset($known[$rel]) && $current !== $known[$rel]) {
                        $plan['modified'][] = $rel;
                    }
                } else {
                    $plan['added'][] = $rel;
                }
            }
        } finally {
            $zip->close();
        }

        foreach ($this->installed->removedFor($manifest) as $rel) {
            $absolute = $this->abs($rel);

            if (file_exists($absolute) || is_link($absolute)) {
                $plan['removed'][] = $rel;

                if (isset($known[$rel]) && is_file($absolute) && hash_file('sha256', $absolute) !== $known[$rel]) {
                    $plan['modified'][] = $rel;
                }
            }
        }

        return $plan;
    }

    /** @param array{sha256:string,size:int} $info */
    private function extract(\ZipArchive $zip, string $rel, array $info, string $destination): void
    {
        $in = $zip->getStream($rel);

        if ($in === false) {
            throw new \RuntimeException('updates_error_zip_invalid');
        }

        $this->makeDir(dirname($destination));
        $out = @fopen($destination, 'xb');

        if ($out === false) {
            fclose($in);

            throw new \RuntimeException('updates_error_storage');
        }

        $context = hash_init('sha256');
        $total = 0;

        try {
            while (!feof($in)) {
                $chunk = fread($in, 65536);

                if ($chunk === false) {
                    break;
                }

                $total += strlen($chunk);

                if ($total > $info['size']) {
                    throw new \RuntimeException('updates_error_hash');
                }

                hash_update($context, $chunk);

                if (fwrite($out, $chunk) !== strlen($chunk)) {
                    throw new \RuntimeException('updates_error_storage');
                }
            }
        } finally {
            fclose($in);
            fclose($out);
        }

        if ($total !== $info['size'] || !hash_equals($info['sha256'], hash_final($context))) {
            throw new \RuntimeException('updates_error_hash');
        }
    }

    /**
     * Copies every file that will be replaced or deleted into backups/<id>/files and writes the plan (what to restore, what to delete
     * again). The plan is complete BEFORE the first file of the shop is touched.
     *
     * @param array{added:list<string>,replaced:list<string>,removed:list<string>,modified:list<string>,unchanged:int} $plan
     * @param array<string,mixed> $manifest
     */
    private function backupFiles(array $plan, array $manifest, string $id): void
    {
        $dir = $this->backupPath($id);
        $this->makeDir($dir . '/files');
        $old = [];

        foreach (array_merge($plan['replaced'], $plan['removed']) as $rel) {
            $source = $this->abs($rel);

            if (is_link($source) || !is_file($source)) {
                throw new \RuntimeException('updates_error_backup_files');
            }

            $target = $dir . '/files/' . $rel;
            $this->makeDir(dirname($target));
            $hash = (string) hash_file('sha256', $source);

            if (!@copy($source, $target) || !hash_equals($hash, (string) hash_file('sha256', $target))) {
                throw new \RuntimeException('updates_error_backup_files');
            }

            $old[$rel] = $hash;
        }

        $this->writeJson($dir . '/manifest-files.json', $manifest['files']);
        $this->writeJson($dir . '/plan.json', ['added' => $plan['added'], 'replaced' => $plan['replaced'], 'removed' => $plan['removed'], 'old' => $old]);
    }

    /** @param array{added:list<string>,replaced:list<string>,removed:list<string>,modified:list<string>,unchanged:int} $plan */
    private function apply(array $plan, string $staging): void
    {
        $last = 'public/index.php';
        $files = array_merge($plan['added'], $plan['replaced']);
        $files = array_values(array_filter($files, fn (string $f): bool => $f !== $last));

        foreach ($files as $rel) {
            $this->place($staging . '/' . $rel, $rel);
        }

        foreach ($plan['removed'] as $rel) {
            if (!@unlink($this->abs($rel))) {
                $this->failedAt = 'delete ' . $rel . $this->reason();

                throw new \RuntimeException('updates_error_write');
            }
        }

        // the entry point goes last: until now every request still ran through the old, complete one
        if (in_array($last, $plan['added'], true) || in_array($last, $plan['replaced'], true)) {
            $this->place($staging . '/' . $last, $last);
        }
    }

    /** A file is copied next to its place and renamed over it: a reader sees the old file or the new one, never half of one. */
    private function place(string $source, string $rel): void
    {
        $target = $this->abs($rel);
        $this->makeDir(dirname($target));
        $tmp = $target . '.ccnew';
        $mode = is_file($target) ? (fileperms($target) & 0777) : (str_starts_with($rel, 'bin/') ? 0755 : 0644);

        if (!@copy($source, $tmp)) {
            $this->failedAt = 'copy ' . $rel . $this->reason();
            @unlink($tmp);

            throw new \RuntimeException('updates_error_write');
        }

        @chmod($tmp, $mode);

        if (!@rename($tmp, $target)) {
            $this->failedAt = 'replace ' . $rel . $this->reason();
            @unlink($tmp);

            throw new \RuntimeException('updates_error_write');
        }

        $this->invalidate($target);
    }

    /** @param array{added:list<string>,replaced:list<string>,removed:list<string>,modified:list<string>,unchanged:int} $plan @param array<string,mixed> $manifest */
    private function verifyApplied(array $plan, array $manifest): void
    {
        foreach (array_merge($plan['added'], $plan['replaced']) as $rel) {
            if (!is_file($this->abs($rel)) || !hash_equals($manifest['files'][$rel]['sha256'], (string) hash_file('sha256', $this->abs($rel)))) {
                throw new \RuntimeException('updates_error_hash');
            }
        }

        foreach ($plan['removed'] as $rel) {
            if (file_exists($this->abs($rel))) {
                $this->failedAt = 'still exists after delete ' . $rel;

                throw new \RuntimeException('updates_error_write');
            }
        }
    }

    /**
     * Puts the files back from the backup and deletes the ones the update added. Needs nothing but the plan and the backup copies, so it
     * also works after a crash. Best effort: it goes on after a failure and reports at the end.
     */
    private function restoreFiles(string $id): bool
    {
        $dir = $this->backupPath($id);
        $plan = $this->readJson($dir . '/plan.json');

        if (!is_array($plan)) {
            return true; // no plan: the plan is written before the first file is touched, so nothing was changed
        }

        $ok = true;

        foreach (array_merge((array) ($plan['replaced'] ?? []), (array) ($plan['removed'] ?? [])) as $rel) {
            $hash = $plan['old'][$rel] ?? null;

            if (!is_string($rel) || !is_string($hash) || !UpdatePaths::isManaged($rel)) {
                $ok = false;
                continue;
            }

            $source = $dir . '/files/' . $rel;
            $target = $this->abs($rel);

            if (is_file($target) && !is_link($target) && hash_equals($hash, (string) hash_file('sha256', $target))) {
                continue;
            }

            $tmp = $target . '.ccnew';
            $this->makeDir(dirname($target));

            if (!is_file($source) || !hash_equals($hash, (string) hash_file('sha256', $source)) || !@copy($source, $tmp)) {
                @unlink($tmp);
                $ok = false;
                continue;
            }

            @chmod($tmp, str_starts_with($rel, 'bin/') ? 0755 : 0644);

            if (!@rename($tmp, $target)) {
                @unlink($tmp);
                $ok = false;
                continue;
            }

            $this->invalidate($target);
        }

        foreach ((array) ($plan['added'] ?? []) as $rel) {
            if (!is_string($rel) || !UpdatePaths::isManaged($rel)) {
                $ok = false;
                continue;
            }

            $target = $this->abs($rel);
            @unlink($target . '.ccnew');

            if ((file_exists($target) || is_link($target)) && !@unlink($target)) {
                $ok = false;
                continue;
            }

            $this->removeEmptyParents(dirname($target));
        }

        return $ok;
    }

    private function removeEmptyParents(string $dir): void
    {
        while ($dir !== $this->root && str_starts_with($dir, $this->root . '/') && @rmdir($dir)) {
            $dir = dirname($dir);
        }
    }

    private function abs(string $rel): string
    {
        if (!UpdatePaths::isManaged($rel)) {
            throw new \RuntimeException('updates_error_path_not_allowed');
        }

        return $this->root . '/' . $rel;
    }

    private function backupPath(string $id): string
    {
        return $this->storage->base() . '/backups/' . $this->safeId($id);
    }

    private function stagingPath(string $id): string
    {
        return $this->storage->base() . '/staging/' . $this->safeId($id);
    }

    private function safeId(string $id): string
    {
        if (!preg_match('/^\d{8}_\d{6}_[0-9.]{5,15}_to_[0-9.]{5,15}$/', $id)) {
            throw new \RuntimeException('updates_error_lock_unreadable');
        }

        return $id;
    }

    /** " (the reason PHP gave)" for the last failed file operation, or an empty string. */
    private function reason(): string
    {
        $message = error_get_last()['message'] ?? '';

        return $message !== '' ? ' (' . mb_substr($message, 0, 200) . ')' : '';
    }

    private function shorten(string $path): string
    {
        $root = str_replace('\\', '/', $this->root);
        $path = str_replace('\\', '/', $path);

        return str_starts_with($path, $root . '/') ? substr($path, strlen($root) + 1) : $path;
    }

    /** Appends one line to storage/logs/update-failure.log: when, from and to which version, which error, which file. @param array<string,mixed> $state */
    private function writeFailureNote(array $state, string $error): void
    {
        $dir = (defined('STORAGE_PATH') ? STORAGE_PATH : $this->root . '/storage') . '/logs';

        if (is_dir($dir)) {
            $line = gmdate('Y-m-d H:i:s') . ' UTC ' . ($state['from'] ?? '?') . ' -> ' . ($state['to'] ?? '?') . ' ' . $error . ' ' . ($state['detail'] ?? '') . "\n";
            @file_put_contents($dir . '/update-failure.log', $line, FILE_APPEND | LOCK_EX);
        }
    }

    private function makeDir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            $this->failedAt = 'create folder ' . $this->shorten($dir) . $this->reason();

            throw new \RuntimeException('updates_error_write');
        }
    }

    private function invalidate(string $file): void
    {
        if (function_exists('opcache_invalidate') && str_ends_with($file, '.php')) {
            @opcache_invalidate($file, true);
        }
    }

    private function resetOpcache(): void
    {
        if (function_exists('opcache_reset') && filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOLEAN)) {
            @opcache_reset();
        }

        clearstatcache(true);
    }

    /** Deletes a folder inside storage/updates (never anything else). */
    private function removeTree(string $dir): void
    {
        $base = realpath($this->storage->base());
        $real = realpath($dir);

        if ($base === false || $real === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR)) {
            return;
        }

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($real, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($real);
    }

    /** Keeps the newest backups only (the database dumps have their own rotation). */
    private function pruneBackups(): void
    {
        $base = $this->storage->base() . '/backups';
        $names = array_values(array_filter(is_dir($base) ? (scandir($base) ?: []) : [], fn (string $n): bool => (bool) preg_match('/^\d{8}_\d{6}_[0-9.]+_to_[0-9.]+$/', $n)));
        rsort($names, SORT_STRING);

        foreach (array_slice($names, self::KEEP_BACKUPS) as $name) {
            $this->removeTree($base . '/' . $name);
        }
    }

    /** @param array<string,mixed> $state */
    private function record(array $state, string $status, ?string $error, int $migrations): void
    {
        $counts = $state['counts'] ?? [];

        try {
            $this->log->add([
                'from' => $state['from'], 'to' => $state['to'], 'status' => $status,
                'new' => $counts['new'] ?? 0, 'changed' => $counts['changed'] ?? 0, 'removed' => $counts['removed'] ?? 0, 'migrations' => $migrations,
                'modified' => $state['modified'] ?? [], 'backup_files' => $state['id'] ?? null, 'backup_db' => $state['db_backup'] ?? null,
                'error' => $error !== '' ? $error : null, 'started' => $state['started'] ?? time(),
            ]);
        } catch (\Throwable $e) {
            error_log('update_log: ' . $e->getMessage());
        }
    }

    /** @return array<string,mixed>|null */
    private function readJson(string $file): ?array
    {
        $json = is_file($file) && filesize($file) < 16 * 1048576 ? file_get_contents($file) : false;
        $data = is_string($json) ? json_decode($json, true, 6) : null;

        return is_array($data) ? $data : null;
    }

    /** @param array<string,mixed> $data */
    private function writeJson(string $file, array $data): void
    {
        if (@file_put_contents($file, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX) === false) {
            throw new \RuntimeException('updates_error_backup_files');
        }
    }

    /** @param array<string,mixed> $files @return array<string,array{sha256:string,size:int}> */
    private function cleanFiles(array $files): array
    {
        $clean = [];

        foreach ($files as $path => $info) {
            if (is_string($path) && is_array($info) && is_string($info['sha256'] ?? null) && is_int($info['size'] ?? null) && UpdatePaths::isManaged($path)) {
                $clean[$path] = ['sha256' => $info['sha256'], 'size' => $info['size']];
            }
        }

        return $clean;
    }

    private function key(\Throwable $e): string
    {
        return $e instanceof \RuntimeException && str_starts_with($e->getMessage(), 'updates_error_') ? $e->getMessage() : 'updates_error_install_failed';
    }

    /** @return array{ok:false,error:string,detail:null} */
    private function fail(string $key): array
    {
        return ['ok' => false, 'error' => $key, 'detail' => null];
    }
}
