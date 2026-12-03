<?php

namespace App\Plugins\Capabilities;

/** The plugin has an admin section. Shown in the sidebar only while the plugin is enabled. */
interface ProvidesAdminMenu
{
    /**
     * @return array{key: string, route: string, icon: string} key: [a-z][a-z0-9_]* (the title is the translation "admin_menu_<key>"),
     *         route: starts with /admin/, icon: a name from _icons.twig
     */
    public function adminMenu(): array;
}
