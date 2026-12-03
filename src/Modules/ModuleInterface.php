<?php

namespace App\Modules;

use CoreCommerce\Core\Application;

/**
 * The entry class of a module (modules/<Name>/module.json says which one). A module knows the core and uses its extension points
 * (MailTransportRegistry, JobRegistry, CronRegistry ...); the core never mentions a module by name.
 */
interface ModuleInterface
{
    /** Add services and extension points. Runs on every start (web, cron, console) before boot(). */
    public function register(Application $app): void;

    /** Everything that needs all services to be registered. */
    public function boot(Application $app): void;
}
