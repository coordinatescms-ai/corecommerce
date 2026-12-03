<?php

namespace App\Services;

use CoreCommerce\Core\Database\Connection;

/**
 * The "System Info" card of System: what the shop runs on. For the administrator only; never passwords, keys or paths of secrets.
 *
 * Every row: label (a translation key), and either text ('value') or a yes/no ('flag'); 'state' = ok | warn | bad | null colours it.
 */
class SystemInfoService
{
    /** Without these the shop does not work. */
    private const REQUIRED_EXTENSIONS = ['pdo_mysql', 'mbstring', 'json', 'openssl', 'ctype', 'fileinfo', 'gd'];
    /** The shop works, but a feature is missing (theme/plugin install, carrier and rate APIs, caching). */
    private const RECOMMENDED_EXTENSIONS = ['zip', 'curl', 'intl', 'opcache', 'redis'];

    public function __construct(private SettingsService $settings)
    {
    }

    /**
     * @return array<int,array{title:string,rows:array<int,array<string,mixed>>}>
     */
    public function groups(): array
    {
        return [
            ['title' => 'sysinfo_group_php', 'rows' => $this->php()],
            ['title' => 'sysinfo_group_extensions', 'rows' => $this->extensions()],
            ['title' => 'sysinfo_group_server', 'rows' => $this->server()],
            ['title' => 'sysinfo_group_database', 'rows' => $this->database()],
            ['title' => 'sysinfo_group_application', 'rows' => $this->application()],
            ['title' => 'sysinfo_group_folders', 'rows' => $this->folders()],
        ];
    }

    /** @return array<int,array<string,mixed>> */
    private function php(): array
    {
        $memory = (string) ini_get('memory_limit');
        $display = filter_var(ini_get('display_errors'), FILTER_VALIDATE_BOOLEAN);

        return [
            $this->text('sysinfo_php_version', PHP_VERSION, version_compare(PHP_VERSION, '8.1.0', '>=') ? 'ok' : 'bad'),
            $this->text('sysinfo_php_sapi', PHP_SAPI),
            $this->text('sysinfo_php_memory', $memory, $this->bytes($memory) !== -1 && $this->bytes($memory) < 128 * 1048576 ? 'warn' : null),
            $this->text('sysinfo_php_time_limit', (string) ini_get('max_execution_time')),
            $this->text('sysinfo_php_upload', (string) ini_get('upload_max_filesize')),
            $this->text('sysinfo_php_post', (string) ini_get('post_max_size')),
            $this->text('sysinfo_php_timezone', date_default_timezone_get()),
            $this->flag('sysinfo_php_display_errors', $display, $display ? 'warn' : 'ok'),
        ];
    }

    /** @return array<int,array<string,mixed>> */
    private function extensions(): array
    {
        $rows = [];

        foreach (self::REQUIRED_EXTENSIONS as $name) {
            $loaded = extension_loaded($name);
            $rows[] = ['label' => $name, 'raw_label' => true, 'flag' => $loaded, 'state' => $loaded ? 'ok' : 'bad'];
        }

        foreach (self::RECOMMENDED_EXTENSIONS as $name) {
            $loaded = extension_loaded($name);
            $rows[] = ['label' => $name, 'raw_label' => true, 'flag' => $loaded, 'state' => $loaded ? 'ok' : 'warn'];
        }

        return $rows;
    }

    /** @return array<int,array<string,mixed>> */
    private function server(): array
    {
        $software = trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', (string) ($_SERVER['SERVER_SOFTWARE'] ?? '')));
        $free = @disk_free_space(BASE_PATH);
        $total = @disk_total_space(BASE_PATH);
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;

        return [
            $this->text('sysinfo_server_software', $software !== '' ? mb_substr($software, 0, 100) : PHP_SAPI),
            $this->text('sysinfo_server_os', php_uname('s') . ' ' . php_uname('r') . ' (' . php_uname('m') . ')'),
            $this->flag('sysinfo_server_https', $secure, $secure ? 'ok' : 'warn'),
            $this->text('sysinfo_server_time', (new \DateTimeImmutable('now'))->format('Y-m-d H:i:s T (P)')),
            $this->text('sysinfo_server_disk', $free !== false && $total !== false && $total > 0
                ? $this->size((int) $free) . ' / ' . $this->size((int) $total)
                : '—', $free !== false && $free < 200 * 1048576 ? 'warn' : null),
        ];
    }

    /** @return array<int,array<string,mixed>> */
    private function database(): array
    {
        try {
            $pdo = Connection::getInstance();
            $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
            $name = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
            $charset = (string) $pdo->query('SELECT @@character_set_database')->fetchColumn();
            $collation = (string) $pdo->query('SELECT @@collation_database')->fetchColumn();
            $stmt = $pdo->prepare('SELECT COUNT(*), COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables WHERE table_schema = ?');
            $stmt->execute([$name]);
            [$tables, $bytes] = $stmt->fetch(\PDO::FETCH_NUM);
            $driver = (string) $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        } catch (\Throwable $e) {
            error_log('System info: database is unavailable: ' . $e->getMessage());

            return [$this->text('sysinfo_db_status', '—', 'bad')];
        }

        return [
            $this->text('sysinfo_db_driver', $driver),
            $this->text('sysinfo_db_version', $version),
            $this->text('sysinfo_db_charset', $charset . ' / ' . $collation, str_starts_with($charset, 'utf8mb4') ? 'ok' : 'warn'),
            $this->text('sysinfo_db_tables', (string) (int) $tables),
            $this->text('sysinfo_db_size', $this->size((int) $bytes)),
        ];
    }

    /** @return array<int,array<string,mixed>> */
    private function application(): array
    {
        $app = \CoreCommerce\Core\Application::getInstance();
        $debug = (bool) $app->getConfig('app.debug');
        $env = (string) $app->getConfig('app.env');
        $mailHost = (string) ($this->settings->get('mail.host') ?? '');
        $mailer = $mailHost !== '' ? 'SMTP' : strtoupper((string) $app->getConfig('mail.mailer'));
        $cacheDriver = (string) $app->getConfig('cache.driver');
        $queue = (string) $app->getConfig('queue.driver');
        $session = (string) $app->getConfig('session.driver');
        $tick = $this->settings->get('cron.last_tick');
        $cronFresh = $tick !== null && $tick !== '' && (time() - (int) strtotime($tick . ' UTC')) < 600;

        return [
            $this->text('sysinfo_app_name', (string) $app->getConfig('app.name')),
            $this->text('sysinfo_app_env', $env, $env === 'production' ? 'ok' : null),
            $this->flag('sysinfo_app_debug', $debug, $debug && $env === 'production' ? 'warn' : null),
            $this->text('sysinfo_app_url', (string) $app->getConfig('app.url')),
            $this->text('sysinfo_app_locale', (string) $app->getConfig('app.locale')),
            $this->text('sysinfo_app_theme', (string) $app->getConfig('theme.default')),
            $this->text('sysinfo_app_cache', $cacheDriver),
            $this->text('sysinfo_app_queue', $queue),
            $this->text('sysinfo_app_session', $session),
            $this->text('sysinfo_app_mail', $mailer . ($mailHost !== '' ? ' (' . 'DB' . ')' : ' (.env)')),
            $this->flag('sysinfo_app_cron', $cronFresh, $cronFresh ? 'ok' : 'warn'),
        ];
    }

    /** @return array<int,array<string,mixed>> */
    private function folders(): array
    {
        $rows = [];

        foreach (['storage/cache', 'storage/logs', 'storage/sessions', 'storage/tmp', 'public/uploads'] as $relative) {
            $path = BASE_PATH . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $writable = is_dir($path) && is_writable($path);
            $rows[] = ['label' => $relative, 'raw_label' => true, 'flag' => $writable, 'state' => $writable ? 'ok' : (is_dir($path) ? 'bad' : 'warn')];
        }

        return $rows;
    }

    /** @return array<string,mixed> */
    private function text(string $label, string $value, ?string $state = null): array
    {
        return ['label' => $label, 'value' => $value !== '' ? $value : '—', 'state' => $state];
    }

    /** @return array<string,mixed> */
    private function flag(string $label, bool $value, ?string $state = null): array
    {
        return ['label' => $label, 'flag' => $value, 'state' => $state];
    }

    /** Bytes of an ini value such as 256M; -1 = unlimited. */
    private function bytes(string $value): int
    {
        $value = trim($value);

        if ($value === '-1') {
            return -1;
        }

        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1073741824,
            'm' => $number * 1048576,
            'k' => $number * 1024,
            default => $number,
        };
    }

    private function size(int $bytes): string
    {
        foreach (['B', 'KB', 'MB', 'GB', 'TB'] as $i => $unit) {
            if ($bytes < 1024 || $unit === 'TB') {
                return ($i === 0 ? (string) $bytes : number_format($bytes, 1, '.', '')) . ' ' . $unit;
            }

            $bytes /= 1024;
        }

        return (string) $bytes;
    }
}
