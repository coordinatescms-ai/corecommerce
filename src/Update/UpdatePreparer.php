<?php

namespace App\Update;

use App\Plugins\CoreVersion;

/**
 * "Download and verify": fetches the package of the release found by the last check (from the update server, or copies it
 * from storage/local_updates), verifies it (PackageVerifier) and runs the preflight checks. The result (the package is kept
 * in storage/updates/packages) is what the installer of the next step starts from; the installer verifies it again.
 *
 * Nothing in the project is changed here.
 */
class UpdatePreparer
{
    public function __construct(
        private UpdateSettings $settings,
        private UpdateChecker $checker,
        private UpdateStorage $storage,
        private TrustedKeys $keys,
        private Preflight $preflight,
        private UpdateHttp $http,
        private PluginCompat $compat,
    ) {
    }

    /** @return array{ok:bool,error:?string} */
    public function prepare(): array
    {
        $problem = $this->settings->configProblem();

        if ($problem !== null) {
            return ['ok' => false, 'error' => $problem];
        }

        $release = $this->settings->lastCheck()['available'];

        if ($release === null) {
            return ['ok' => false, 'error' => 'updates_error_no_available'];
        }

        if (($release['php_ok'] ?? true) === false) {
            return ['ok' => false, 'error' => 'updates_error_php_old'];
        }

        try {
            $this->storage->packages();
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }

        $lock = @fopen($this->storage->base() . DIRECTORY_SEPARATOR . 'prepare.lock', 'c');

        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return ['ok' => false, 'error' => 'updates_error_busy'];
        }

        $path = null;

        try {
            @set_time_limit(300);
            $this->settings->clearPrepared();
            $this->storage->prune();

            $source = $this->settings->source();
            $path = $this->storage->packagePath($this->storage->packageName((string) $release['version']));

            if ($source === UpdateSettings::SOURCE_REMOTE) {
                $this->download($release, $path);
            } else {
                $this->copyLocal($release, $path);
            }

            $verified = (new PackageVerifier($this->keys->raw()))->verify($path, CoreVersion::current(), PHP_VERSION, $release);
            $report = $this->preflight->run($verified['manifest'], $source);

            $this->settings->savePrepared([
                'version' => $verified['manifest']['version'],
                'file' => basename($path),
                'sha256' => hash_file('sha256', $path),
                'size' => filesize($path),
                'key_id' => $verified['key_id'],
                'verified_at' => gmdate('Y-m-d H:i:s'),
                'source' => $source,
                'ok' => $report['ok'],
                'counts' => $report['counts'],
                'checks' => $report['checks'],
                'plugins' => $this->compat->warnings($verified['manifest']),
            ]);

            return ['ok' => true, 'error' => null];
        } catch (\RuntimeException $e) {
            if ($path !== null) {
                @unlink($path);
                @unlink($path . '.part');
            }

            $key = str_starts_with($e->getMessage(), 'updates_error_') ? $e->getMessage() : 'updates_error_unreachable';

            return ['ok' => false, 'error' => $key];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** The verified package, null when there is none (or its file is gone). @return array<string,mixed>|null */
    public function current(): ?array
    {
        $prepared = $this->settings->prepared();

        if ($prepared === null) {
            return null;
        }

        if (!is_file($this->storage->packagePath($prepared['file']))) {
            $this->settings->clearPrepared();

            return null;
        }

        return $prepared;
    }

    /** Forgets the verified package and deletes its file. */
    public function discard(): void
    {
        $this->settings->clearPrepared();
        $this->storage->prune();
    }

    /** @param array<string,mixed> $release @throws \RuntimeException */
    private function download(array $release, string $path): void
    {
        $package = $release['package'] ?? null;

        if (!is_array($package) || !is_string($package['url'] ?? null) || !is_int($package['size'] ?? null) || !is_string($package['sha256'] ?? null)) {
            throw new \RuntimeException('updates_error_feed_invalid');
        }

        $part = $path . '.part';
        $this->http->download($package['url'], $part, $package['size']);

        if (filesize($part) !== $package['size']) {
            throw new \RuntimeException('updates_error_size');
        }

        if (!hash_equals($package['sha256'], (string) hash_file('sha256', $part))) {
            throw new \RuntimeException('updates_error_hash');
        }

        if (!rename($part, $path)) {
            throw new \RuntimeException('updates_error_storage');
        }
    }

    /** @param array<string,mixed> $release @throws \RuntimeException */
    private function copyLocal(array $release, string $path): void
    {
        $file = $release['file'] ?? null;

        if (!is_string($file) || !preg_match('/^[A-Za-z0-9._\-]{1,100}\.zip$/', $file)) {
            throw new \RuntimeException('updates_error_zip_invalid');
        }

        $source = $this->checker->localDir() . DIRECTORY_SEPARATOR . $file;

        if (!is_file($source) || is_link($source) || filesize($source) > UpdateFeed::MAX_PACKAGE_BYTES || !@copy($source, $path)) {
            throw new \RuntimeException('updates_error_zip_invalid');
        }
    }
}
