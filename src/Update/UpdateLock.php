<?php

namespace App\Update;

/**
 * storage/updates/update.lock: "an update is in progress" and, in the same file, how far it got (the state of the installer).
 *
 * The file is created atomically (two administrators cannot both start an update). It is removed only when the update is
 * finished or rolled back; a lock left by a crash is NOT removed silently: the page shows it and offers "roll back".
 * A second file, install.run, is held with flock while PHP is really working, so "still running" and "died" can be told apart.
 */
final class UpdateLock
{
    public const PHASES = ['backup', 'applying', 'files_applied', 'migrations_failed', 'rollback_failed'];

    /** @var resource|null */
    private $running = null;

    public function __construct(private UpdateStorage $storage)
    {
    }

    private function file(): string
    {
        return $this->storage->base() . DIRECTORY_SEPARATOR . 'update.lock';
    }

    /** Takes the lock; false when an update is already in progress. @param array<string,mixed> $state */
    public function acquire(array $state): bool
    {
        $this->ensureDir();
        $handle = @fopen($this->file(), 'x');

        if ($handle === false) {
            return false;
        }

        fwrite($handle, (string) json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        fclose($handle);

        return true;
    }

    /** @return array<string,mixed>|null null = no update in progress (or the file is unreadable: treated as an empty state of a crashed one) */
    public function read(): ?array
    {
        if (!is_file($this->file())) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($this->file()), true, 8);

        return is_array($data) ? $data : ['phase' => 'rollback_failed', 'error' => 'updates_error_lock_unreadable'];
    }

    /** @param array<string,mixed> $state */
    public function write(array $state): void
    {
        $tmp = $this->file() . '.tmp';

        if (@file_put_contents($tmp, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) === false || !@rename($tmp, $this->file())) {
            @unlink($tmp);

            throw new \RuntimeException('updates_error_storage');
        }
    }

    public function release(): void
    {
        @unlink($this->file());
    }

    /** Marks "PHP is working on the update now"; false when another request is. */
    public function startRunning(): bool
    {
        $this->ensureDir();
        $handle = @fopen($this->storage->base() . DIRECTORY_SEPARATOR . 'install.run', 'c');

        if ($handle === false || !flock($handle, LOCK_EX | LOCK_NB)) {
            return false;
        }

        $this->running = $handle;

        return true;
    }

    public function stopRunning(): void
    {
        if (is_resource($this->running)) {
            flock($this->running, LOCK_UN);
            fclose($this->running);
        }

        $this->running = null;
    }

    private function ensureDir(): void
    {
        if (!is_dir($this->storage->base()) && !@mkdir($this->storage->base(), 0750, true) && !is_dir($this->storage->base())) {
            throw new \RuntimeException('updates_error_storage');
        }
    }
}
