<?php

namespace App\Plugins\Capabilities;

/** The plugin has its own pages or endpoints: it registers them with RouteLoader (the shop calls this once per request, before routing). */
interface ProvidesRoutes
{
    public function registerRoutes(): void;
}
