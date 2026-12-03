<?php

namespace App\Plugins\Capabilities;

/** The plugin has templates, used in Twig as "@<namespace>/file.twig". */
interface ProvidesViews
{
    /** [a-z][a-z0-9_]{0,31} */
    public function viewsNamespace(): string;

    public function viewsPath(): string;
}
