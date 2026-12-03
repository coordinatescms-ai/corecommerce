<?php

namespace App\Admin;

/**
 * Sections of the admin sidebar. A section without a route is shown as "coming soon"
 * until its page exists: set its route here when the page is added.
 */
class AdminMenu
{
    /** @var list<array{key:string,icon:string,route:string}> items added by modules, shown after "System" */
    private static array $added = [];

    /**
     * A module adds its own section (the translation key is "admin_menu_<key>", the icon is a name from _icons.twig).
     * No module = no item: the menu only knows what is connected.
     */
    public static function add(string $key, string $route, string $icon): void
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,31}$/', $key) && str_starts_with($route, '/admin/')) {
            self::$added[$key] = ['key' => $key, 'icon' => $icon, 'route' => $route];
        }
    }

    /**
     * @return array<int, array{key: string, icon: string, route: ?string}>
     */
    public static function items(): array
    {
        $items = [
            ['dashboard', '/admin'],
            ['orders', '/admin/orders'],
            ['products', '/admin/products'],
            ['categories', '/admin/categories'],
            ['attributes', '/admin/attributes'],
            ['users', '/admin/users'],
            ['plugins', '/admin/plugins'],
            ['themes', '/admin/themes'],
            ['content', '/admin/content'],
            ['settings', '/admin/settings'],
            ['system', '/admin/system'],
            ['analytics', '/admin/analytics'],
            ['stock', '/admin/stock'],
            ['reviews', '/admin/reviews'],
            ['migrations', '/admin/migrations'],
        ];

        $menu = array_map(
            fn (array $item) => ['key' => $item[0], 'icon' => $item[0], 'route' => $item[1]],
            $items
        );
        $at = array_search('system', array_column($menu, 'key'), true);
        array_splice($menu, $at === false ? count($menu) : $at + 1, 0, array_values(self::$added));

        return $menu;
    }
}
