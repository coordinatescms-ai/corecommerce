<?php

define('BASE_PATH', __DIR__);
define('PUBLIC_PATH', BASE_PATH . DIRECTORY_SEPARATOR . 'public');
define('SRC_PATH', BASE_PATH . DIRECTORY_SEPARATOR . 'src');
define('STORAGE_PATH', BASE_PATH . DIRECTORY_SEPARATOR . 'storage');
define('MODULES_PATH', BASE_PATH . DIRECTORY_SEPARATOR . 'modules');
define('PLUGINS_PATH', BASE_PATH . DIRECTORY_SEPARATOR . 'plugins');
define('THEMES_PATH', BASE_PATH . DIRECTORY_SEPARATOR . 'themes');
define('CONFIG_PATH', SRC_PATH . DIRECTORY_SEPARATOR . 'Config');
define('VENDOR_PATH', BASE_PATH . DIRECTORY_SEPARATOR . 'vendor');

require_once VENDOR_PATH . DIRECTORY_SEPARATOR . 'autoload.php';

if (file_exists(BASE_PATH . DIRECTORY_SEPARATOR . '.env')) {
    $dotenv = Dotenv\Dotenv::createImmutable(BASE_PATH);
    $dotenv->load();
}

$config = [
    'app' => [
        'name' => $_ENV['APP_NAME'] ?? 'CoreCommerce',
        'env' => $_ENV['APP_ENV'] ?? 'production',
        'debug' => ($_ENV['APP_DEBUG'] ?? 'false') === 'true',
        'url' => $_ENV['APP_URL'] ?? 'http://localhost',
        'locale' => $_ENV['APP_LOCALE'] ?? 'en',
        'timezone' => $_ENV['APP_TIMEZONE'] ?? 'UTC',
        'currency' => $_ENV['APP_CURRENCY'] ?? 'USD',
        'key' => $_ENV['APP_KEY'] ?? '',
    ],
    'security' => [
        // TRUST_PROXY=true: believe X-Forwarded-Proto of a reverse proxy that ends TLS. Never enable it when clients can reach PHP directly.
        'trust_proxy' => ($_ENV['TRUST_PROXY'] ?? 'false') === 'true',
        // TRUSTED_PROXIES: addresses or CIDR ranges of the reverse proxies (comma separated; "*" = every connection comes through the proxy).
        // Read only with TRUST_PROXY=true; empty = local and private addresses. Used to find the real visitor address behind a proxy or CDN.
        'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) ($_ENV['TRUSTED_PROXIES'] ?? ''))), static fn(string $v): bool => $v !== '')),
        // SECURITY_DISABLE=true switches the HTTPS redirect, HSTS and CSP off: the way back if a setting locked the site.
        'disabled' => ($_ENV['SECURITY_DISABLE'] ?? 'false') === 'true',
    ],
    // Paid plugins (see docs/plugins.md). A paid plugin is switched on with a license key from the seller; the key is checked once
    // by the license server, which answers with a signed token bound to this domain. Nothing else needs to be set.
    // 'server_url': the license server (https; http only for localhost).
    // 'trusted_keys': extra public keys (base64) whose license tokens are trusted besides the built-in one. Leave empty otherwise.
    'licenses' => [
        'server_url' => 'https://corecommerce.website/license/api.php',
        'trusted_keys' => [],
    ],
    // Updates (Settings -> Updates). Set here, not in the admin, on purpose.
    // 'source': 'remote' = packages come from the update server, 'local' = from the storage/local_updates/ folder.
    // 'server_url': address of the update server (https; http only for localhost). It serves the file updates.json.
    'updates' => [
        'source' => 'remote',
        //'source' => 'local',
        'server_url' => 'https://corecommerce.website/remote',
        // Extra public keys (base64, from `php bin/release keygen`) whose signature is trusted besides the key of the project:
        // for a fork or a company with its own update server. Leave empty otherwise. Not editable in the admin.
        'trusted_keys' => [],
    ],
    'database' => [
        'host' => $_ENV['DB_HOST'] ?? 'localhost',
        'port' => $_ENV['DB_PORT'] ?? '3306',
        'database' => $_ENV['DB_DATABASE'] ?? 'ecommerce',
        'username' => $_ENV['DB_USERNAME'] ?? 'root',
        'password' => $_ENV['DB_PASSWORD'] ?? '',
        'charset' => $_ENV['DB_CHARSET'] ?? 'utf8mb4',
        'collation' => $_ENV['DB_COLLATION'] ?? 'utf8mb4_unicode_ci',
        'prefix' => $_ENV['DB_PREFIX'] ?? '',
    ],
    'session' => [
        'driver' => $_ENV['SESSION_DRIVER'] ?? 'file',
        'lifetime' => (int)($_ENV['SESSION_LIFETIME'] ?? 120),
        'path' => STORAGE_PATH . DIRECTORY_SEPARATOR . 'sessions',
    ],
    // number of product cards in a row of a catalog page (3 or 4): the page size is chosen from it (3 -> 9, 4 -> 12 products)
    'catalog' => [
        'columns' => (int) ($_ENV['CATALOG_COLUMNS'] ?? 3),
    ],
    'cache' => [
        'driver' => $_ENV['CACHE_DRIVER'] ?? 'file',
        'path' => STORAGE_PATH . DIRECTORY_SEPARATOR . 'cache',
        'prefix' => $_ENV['CACHE_PREFIX'] ?? 'corecommerce_',
    ],
    'redis' => [
        'host' => $_ENV['REDIS_HOST'] ?? '127.0.0.1',
        'password' => $_ENV['REDIS_PASSWORD'] ?? null,
        'port' => $_ENV['REDIS_PORT'] ?? 6379,
    ],
    'mail' => [
        'mailer' => $_ENV['MAIL_MAILER'] ?? 'smtp',
        'host' => $_ENV['MAIL_HOST'] ?? 'smtp.mailtrap.io',
        'port' => $_ENV['MAIL_PORT'] ?? 2525,
        'username' => $_ENV['MAIL_USERNAME'] ?? null,
        'password' => $_ENV['MAIL_PASSWORD'] ?? null,
        'encryption' => $_ENV['MAIL_ENCRYPTION'] ?? null,
        'from' => [
            'address' => $_ENV['MAIL_FROM_ADDRESS'] ?? 'noreply@corecommerce.com',
            'name' => $_ENV['MAIL_FROM_NAME'] ?? 'CoreCommerce',
        ],
    ],
    'queue' => [
        'driver' => $_ENV['QUEUE_DRIVER'] ?? 'sync',
    ],
    'logging' => [
        'channel' => $_ENV['LOG_CHANNEL'] ?? 'stack',
        'level' => $_ENV['LOG_LEVEL'] ?? 'debug',
        'path' => STORAGE_PATH . DIRECTORY_SEPARATOR . 'logs',
    ],
    'views' => [
        'path' => THEMES_PATH,
        'compiled' => STORAGE_PATH . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'views',
        'cache' => ($_ENV['VIEW_CACHE'] ?? 'true') === 'true',
    ],
    'theme' => [
        'default' => $_ENV['THEME_DEFAULT'] ?? 'default',
    ],
    'i18n' => [
        'locales' => [
            'en' => [
                'name' => 'English',
                'native_name' => 'English',
                'flag' => '🇺🇸',
                'date_format' => 'Y-m-d',
                'time_format' => 'H:i:s',
                'decimal_point' => '.',
                'thousands_separator' => ',',
                'currency_symbol' => [
                    'USD' => '$',
                    'EUR' => '€',
                    'GBP' => '£',
                ],
                'currency_symbol_position' => 'before',
            ],
            'uk' => [
                'name' => 'Ukrainian',
                'native_name' => 'Українська',
                'flag' => '🇺🇦',
                'date_format' => 'd.m.Y',
                'time_format' => 'H:i:s',
                'decimal_point' => ',',
                'thousands_separator' => ' ',
                'currency_symbol' => [
                    'UAH' => '₴',
                    'USD' => '$',
                    'EUR' => '€',
                ],
                'currency_symbol_position' => 'after',
            ],
            'de' => [
                'name' => 'German',
                'native_name' => 'Deutsch',
                'flag' => '🇩🇪',
                'date_format' => 'd.m.Y',
                'time_format' => 'H:i:s',
                'decimal_point' => ',',
                'thousands_separator' => '.',
                'currency_symbol' => [
                    'EUR' => '€',
                    'USD' => '$',
                ],
                'currency_symbol_position' => 'after',
            ],
        ],
    ],
];
