<?php

namespace App\Controllers;

use App\Plugins\PluginExtensions;
use CoreCommerce\Controllers\BaseController;

/** GET /plugin-assets/{slug}/{path}: public files of an enabled plugin (see ProvidesAssets). Nothing outside the folder, only listed types. */
class PluginAssetController extends BaseController
{
    private const TYPES = [
        'css' => 'text/css; charset=UTF-8',
        'js' => 'application/javascript; charset=UTF-8',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'svg' => 'image/svg+xml',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
    ];

    public function serve($slug, $path)
    {
        $root = is_string($slug) && preg_match('/^[a-z0-9][a-z0-9-]{1,48}$/', $slug) ? PluginExtensions::assetsOf($slug) : null;
        $path = (string) $path;
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if ($root === null || !isset(self::TYPES[$ext]) || str_contains($path, "\0")) {
            $this->notFound();
            return;
        }

        $base = realpath($root);
        $file = $base === false ? false : realpath($base . DIRECTORY_SEPARATOR . $path);

        if ($file === false || !str_starts_with($file, $base . DIRECTORY_SEPARATOR) || !is_file($file)) {
            $this->notFound();
            return;
        }

        $etag = '"' . md5($file . filemtime($file) . filesize($file)) . '"';
        header('ETag: ' . $etag);
        header('Cache-Control: public, max-age=86400');
        header('X-Content-Type-Options: nosniff');

        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
            http_response_code(304);
            return;
        }

        header('Content-Type: ' . self::TYPES[$ext]);

        if ($ext === 'svg') {
            header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
        }

        header('Content-Length: ' . filesize($file));
        readfile($file);
    }
}
