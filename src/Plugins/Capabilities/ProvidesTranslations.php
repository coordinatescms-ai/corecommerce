<?php

namespace App\Plugins\Capabilities;

/** The plugin has translation files: <dir>/<locale>/<file>.php. A key "<file>.<key>" in a template. */
interface ProvidesTranslations
{
    public function langPath(): ?string;
}
