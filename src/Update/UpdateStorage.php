<?php

namespace App\Update;

/** storage/updates: downloaded and checked packages (later: backups). Closed from the web like storage/backups. */
final class UpdateStorage
{
    public function __construct(private ?string $base = null)
    {
        $this->base ??= (defined('STORAGE_PATH') ? STORAGE_PATH : UpdatePaths::root() . '/storage') . DIRECTORY_SEPARATOR . 'updates';
    }

    public function base(): string
    {
        return $this->base;
    }

    /** Folder of the packages (created, closed to the web). */
    public function packages(): string
    {
        return $this->protectedDir($this->base . DIRECTORY_SEPARATOR . 'packages');
    }

    /** File name of the package of a version (the name is built here, never taken from outside). */
    public function packageName(string $version): string
    {
        if (!preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}$/', $version)) {
            throw new \InvalidArgumentException('version');
        }

        return 'corecommerce-' . $version . '.zip';
    }

    public function packagePath(string $name): string
    {
        return $this->packages() . DIRECTORY_SEPARATOR . basename($name);
    }

    /** Is there an update in progress (the lock of the installer, a later step)? */
    public function locked(): bool
    {
        return is_file($this->base . DIRECTORY_SEPARATOR . 'update.lock');
    }

    /** Deletes every package except $keep. */
    public function prune(?string $keep = null): void
    {
        $dir = $this->base . DIRECTORY_SEPARATOR . 'packages';

        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $name) {
            if (preg_match('/^corecommerce-\d+\.\d+\.\d+\.zip(\.part)?$/', $name) && $name !== $keep) {
                @unlink($dir . DIRECTORY_SEPARATOR . $name);
            }
        }
    }

    private function protectedDir(string $dir): string
    {
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException('updates_error_storage');
        }

        foreach ([$this->base, $dir] as $folder) {
            foreach (['.htaccess' => "Require all denied\nDeny from all\n", 'index.html' => ''] as $file => $content) {
                if (!is_file($folder . DIRECTORY_SEPARATOR . $file)) {
                    @file_put_contents($folder . DIRECTORY_SEPARATOR . $file, $content);
                }
            }
        }

        return $dir;
    }
}
