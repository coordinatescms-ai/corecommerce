<?php

declare(strict_types=1);

namespace App\Feed;

/**
 * The files of one feed in its folder (storage/<plugin>/feed.xml and feed.xml.gz). A feed is written to feed.xml.new first
 * and is moved to its place only when it is complete, so the marketplace never reads half of a file.
 */
final class FeedFile
{
    public const NAME = 'feed.xml';

    public function __construct(private string $dir)
    {
    }

    public function path(bool $gzip = false): string
    {
        return rtrim($this->dir, '/\\') . DIRECTORY_SEPARATOR . self::NAME . ($gzip ? '.gz' : '');
    }

    public function exists(bool $gzip = false): bool
    {
        return is_file($this->path($gzip));
    }

    /** Where the writer puts the feed until it is complete. */
    public function temporary(): string
    {
        return $this->path() . '.new';
    }

    /** Makes the folder when it is missing; false when it cannot be made. */
    public function prepare(): bool
    {
        return is_dir($this->dir) || @mkdir($this->dir, 0775, true) || is_dir($this->dir);
    }

    /**
     * Moves the finished temporary file (and its compressed copy) to the place of the feed.
     * The compressed copy follows the file, or is removed when the option is off. False when the file could not be moved.
     */
    public function publish(bool $gzip): bool
    {
        $tmp = $this->temporary();

        if (!@rename($tmp, $this->path())) {
            @unlink($tmp);
            @unlink($tmp . '.gz');

            return false;
        }

        if ($gzip) {
            @rename($tmp . '.gz', $this->path(true));
        } else {
            @unlink($this->path(true));
        }

        return true;
    }
}
