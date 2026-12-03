<?php

namespace App\Plugins\Capabilities;

/**
 * The plugin has public files (css, js, images, fonts). The folder is served at /plugin-assets/<slug>/<file>
 * while the plugin is enabled. Only these extensions are served: css js png jpg jpeg gif webp svg woff woff2.
 */
interface ProvidesAssets
{
    public function assetsPath(): string;
}
