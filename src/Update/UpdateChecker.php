<?php

namespace App\Update;

use App\Plugins\CoreVersion;

/**
 * "Check for updates": asks the update server (remote) or looks into storage/local_updates (local) and reports
 * the newest release that is newer than the installed version. It only reads: nothing is downloaded or installed here.
 */
class UpdateChecker
{
    public const FEED_FILE = 'updates.json';
    public const MIN_SECONDS_BETWEEN_CHECKS = 5;
    public const LOCAL_MAX_PACKAGES = 50;
    public const MANIFEST_MAX_BYTES = 2097152;

    /** @var callable|null fn(string $url): string, replaces the network (tests) */
    private $fetcher;

    public function __construct(private UpdateSettings $settings, ?callable $fetcher = null, private ?string $localDir = null)
    {
        $this->fetcher = $fetcher;
        $this->localDir ??= (defined('STORAGE_PATH') ? STORAGE_PATH : dirname(__DIR__, 2) . '/storage') . DIRECTORY_SEPARATOR . 'local_updates';
    }

    public function localDir(): string
    {
        return $this->localDir;
    }

    /**
     * Runs the check and remembers the result (time, status, the release found).
     *
     * @return array{ok:bool,error:?string,available:?array<string,mixed>}
     */
    public function check(): array
    {
        $problem = $this->settings->configProblem();

        if ($problem !== null) {
            $this->settings->recordCheck(false, $problem, null);

            return ['ok' => false, 'error' => $problem, 'available' => null];
        }

        $last = $this->settings->lastCheck()['at'];

        if ($last !== null && time() - (int) strtotime($last . ' UTC') < self::MIN_SECONDS_BETWEEN_CHECKS) {
            return ['ok' => false, 'error' => 'updates_error_too_fast', 'available' => null];
        }

        try {
            $releases = $this->settings->source() === UpdateSettings::SOURCE_LOCAL ? $this->localReleases() : $this->remoteReleases();
        } catch (\RuntimeException $e) {
            $key = str_starts_with($e->getMessage(), 'updates_error_') ? $e->getMessage() : 'updates_error_unreachable';
            $this->settings->recordCheck(false, $key, null);

            return ['ok' => false, 'error' => $key, 'available' => null];
        }

        $available = $this->newest($releases);
        $this->settings->recordCheck(true, null, $available);

        return ['ok' => true, 'error' => null, 'available' => $available];
    }

    /**
     * Packages found in the local folder (for the page: shown without a check).
     *
     * @return list<array<string,mixed>> release + 'file'
     * @throws \RuntimeException message = translation key
     */
    public function localPackages(): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('updates_error_zip_missing');
        }

        if (!is_dir($this->localDir)) {
            return [];
        }

        $found = [];
        $names = array_filter(scandir($this->localDir) ?: [], fn (string $n): bool => (bool) preg_match('/^[A-Za-z0-9._\-]{1,100}\.zip$/', $n));
        sort($names, SORT_STRING);

        foreach (array_slice($names, 0, self::LOCAL_MAX_PACKAGES) as $name) {
            $path = $this->localDir . DIRECTORY_SEPARATOR . $name;

            if (!is_file($path) || is_link($path) || filesize($path) > UpdateFeed::MAX_PACKAGE_BYTES) {
                continue;
            }

            $manifest = $this->readManifest($path);

            if ($manifest !== null) {
                $found[] = $manifest + ['file' => $name];
            }
        }

        usort($found, fn (array $a, array $b): int => version_compare($b['version'], $a['version']));

        return $found;
    }

    /** Creates the local folder (closed to the web, like the backups) so the administrator has a place to put packages. */
    public function ensureLocalDir(): bool
    {
        if (!is_dir($this->localDir) && !@mkdir($this->localDir, 0750, true) && !is_dir($this->localDir)) {
            return false;
        }

        foreach (['.htaccess' => "Require all denied\nDeny from all\n", 'index.html' => ''] as $name => $content) {
            if (!is_file($this->localDir . DIRECTORY_SEPARATOR . $name)) {
                @file_put_contents($this->localDir . DIRECTORY_SEPARATOR . $name, $content);
            }
        }

        return is_dir($this->localDir);
    }

    /** @return list<array<string,mixed>> @throws \RuntimeException */
    private function remoteReleases(): array
    {
        $server = $this->settings->serverUrl();
        $url = $server . '/' . self::FEED_FILE;
        $body = $this->fetcher !== null ? ($this->fetcher)($url) : (new UpdateHttp())->get($url);

        return UpdateFeed::parseFeed($body, $server);
    }

    /** @return list<array<string,mixed>> @throws \RuntimeException */
    private function localReleases(): array
    {
        $this->ensureLocalDir();

        return $this->localPackages();
    }

    /** The newest release that is newer than the installed version, null = the installed one is the newest. */
    private function newest(array $releases): ?array
    {
        $best = null;

        foreach ($releases as $release) {
            if (version_compare($release['version'], CoreVersion::current(), '>') && ($best === null || version_compare($release['version'], $best['version'], '>'))) {
                $best = $release;
            }
        }

        if ($best !== null) {
            $best['php_ok'] = version_compare(PHP_VERSION, $best['min_php'], '>=');
        }

        return $best;
    }

    /** manifest.json of a zip, read without unpacking; null for a zip that is not a package of this product. */
    private function readManifest(string $path): ?array
    {
        $zip = new \ZipArchive();

        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            return null;
        }

        try {
            $stat = $zip->statName('manifest.json');

            if ($stat === false || $stat['size'] > self::MANIFEST_MAX_BYTES) {
                return null;
            }

            $json = $zip->getFromName('manifest.json', self::MANIFEST_MAX_BYTES);

            return is_string($json) ? UpdateFeed::parseManifest($json) : null;
        } finally {
            $zip->close();
        }
    }
}
