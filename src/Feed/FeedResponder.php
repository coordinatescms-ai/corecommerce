<?php

declare(strict_types=1);

namespace App\Feed;

/**
 * Sends a feed file to the marketplace at the secret address. A wrong secret, a switched-off integration or a missing file
 * looks like a page that does not exist (the address is not a place to find out whether the integration exists).
 */
final class FeedResponder
{
    /** @param \Closure():string $token the secret (asked only when the integration is on: asking can create it) */
    public function __construct(private FeedFile $file, private \Closure $token, private bool $enabled, private bool $gzipAllowed = false)
    {
    }

    /**
     * @param string $name the last part of the address: "<secret>.xml", "<secret>.xml.gz" (only when gzip is allowed) or just "<secret>"
     * @param bool $withExtension false when the route already cut ".xml" off
     */
    public function send(string $name, bool $withExtension = true): void
    {
        $gzip = false;
        $token = $name;

        if ($withExtension) {
            $gzip = $this->gzipAllowed && str_ends_with($name, '.xml.gz');
            $token = $gzip ? substr($name, 0, -7) : (str_ends_with($name, '.xml') ? substr($name, 0, -4) : '');
        }

        if ($token === '' || !$this->enabled || !hash_equals(($this->token)(), $token) || !$this->file->exists($gzip)) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=UTF-8');
            echo 'Not found';

            return;
        }

        $path = $this->file->path($gzip);
        header('Content-Type: ' . ($gzip ? 'application/gzip' : 'application/xml; charset=UTF-8'));
        header('Content-Length: ' . filesize($path));
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', (int) filemtime($path)) . ' GMT');
        header('Cache-Control: private, max-age=300');
        header('X-Robots-Tag: noindex');
        readfile($path);
    }
}
