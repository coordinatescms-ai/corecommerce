<?php

namespace App\Update;

use App\Plugins\CoreVersion;
use CoreCommerce\Core\I18n\Translator;

/**
 * `php bin/console update:*`: the same update, from the command line (no web time limit: the way for big databases and for hosts
 * where the page is killed after 30 seconds). It uses the very services of the admin page, so the two can never disagree.
 *
 *   update:status    version, source, last check, the prepared package, an unfinished update
 *   update:check     ask the update server (or storage/local_updates) for a newer version
 *   update:prepare   download and verify the package (nothing is installed)
 *   update:install   install the prepared package (phase 1), then run update:finish as a NEW process (phase 2)
 *   update:finish    phase 2: database migrations and caches (also the way to repeat it after a failed migration)
 *   update:rollback  put the old files back
 */
final class UpdateConsole
{
    public const COMMANDS = ['update:status', 'update:check', 'update:prepare', 'update:install', 'update:finish', 'update:rollback'];

    public function __construct(
        private UpdateSettings $settings,
        private UpdateChecker $checker,
        private UpdatePreparer $preparer,
        private UpdateInstaller $installer,
        private Translator $translator,
        private ?string $consoleScript = null,
    ) {
        $this->consoleScript ??= UpdatePaths::root() . '/bin/console';
    }

    /** @return int exit code */
    public function run(string $command): int
    {
        return match ($command) {
            'update:status' => $this->status(),
            'update:check' => $this->check(),
            'update:prepare' => $this->result($this->preparer->prepare(), 'flash_updates_prepared', $this->showPrepared(...)),
            'update:install' => $this->install(),
            'update:finish' => $this->finish(),
            'update:rollback' => $this->result($this->installer->rollback(), 'flash_updates_rolled_back'),
            default => 1,
        };
    }

    private function status(): int
    {
        $this->line('version', CoreVersion::current());
        $problem = $this->settings->configProblem();
        $this->line('source', $this->settings->source() . ($this->settings->source() === UpdateSettings::SOURCE_REMOTE ? ' ' . $this->settings->serverUrl() : ''));

        if ($problem !== null) {
            $this->line('config', $this->t($problem));
        }

        $last = $this->settings->lastCheck();
        $this->line('checked', $last['at'] !== null ? $last['at'] . ' UTC (' . ($last['status'] ?? '-') . ')' : '-');
        $this->line('available', $last['available']['version'] ?? '-');
        $prepared = $this->preparer->current();
        $this->line('prepared', $prepared !== null ? $prepared['version'] . ($prepared['ok'] ? '' : ' (blocked by the pre-checks)') : '-');

        if ($prepared !== null) {
            $this->showPlugins($prepared);
        }

        $state = $this->installer->state();

        if ($state !== null) {
            $this->line('update', ($state['from'] ?? '?') . ' -> ' . ($state['to'] ?? '?') . ', phase ' . ($state['phase'] ?? '?') . (!empty($state['running']) ? ' (running now)' : ''));
        }

        return 0;
    }

    private function check(): int
    {
        $result = $this->checker->check();

        if (!$result['ok']) {
            return $this->fail($result['error']);
        }

        echo $result['available'] === null ? $this->t('flash_updates_latest') : $this->t('updates_available', ['version' => $result['available']['version']]), "\n";

        return 0;
    }

    private function install(): int
    {
        $result = $this->installer->install();

        if (!$result['ok']) {
            return $this->fail($result['error']);
        }

        echo $this->t('flash_updates_installed'), "\n";

        // phase 2 must run the NEW code: a new process
        if (!function_exists('proc_open')) {
            echo "Run now: php bin/console update:finish\n";

            return 0;
        }

        // the same PHP with the same settings that were given on the command line (-d) for this run
        $command = [PHP_BINARY, '-d', 'variables_order=' . ini_get('variables_order'), '-d', 'memory_limit=' . ini_get('memory_limit'), (string) $this->consoleScript, 'update:finish'];
        $process = @proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);

        if (!is_resource($process)) {
            echo "Run now: php bin/console update:finish\n";

            return 0;
        }

        return proc_close($process);
    }

    private function finish(): int
    {
        $result = $this->installer->finish();

        if (!$result['ok']) {
            if (($result['detail'] ?? null) !== null) {
                fwrite(STDERR, $result['detail'] . "\n");
            }

            return $this->fail($result['error'], 'update:rollback');
        }

        echo $this->t('flash_updates_finished'), "\n";

        return 0;
    }

    /** @param array{ok:bool,error:?string} $result */
    private function result(array $result, string $successKey, ?\Closure $after = null): int
    {
        if (!$result['ok']) {
            return $this->fail($result['error']);
        }

        echo $this->t($successKey), "\n";

        if ($after !== null) {
            $after();
        }

        return 0;
    }

    private function showPrepared(): void
    {
        $prepared = $this->preparer->current();

        if ($prepared === null) {
            return;
        }

        $c = $prepared['counts'] ?? [];
        echo $this->t('updates_prepared_counts', ['new' => $c['new'] ?? 0, 'changed' => $c['changed'] ?? 0, 'unchanged' => $c['unchanged'] ?? 0, 'removed' => $c['removed'] ?? 0]), "\n";

        foreach ($prepared['checks'] ?? [] as $check) {
            echo ($check['ok'] ? '  [ok]   ' : '  [FAIL] ') . $this->t('updates_pf_' . $check['id']) . "\n";
        }

        $this->showPlugins($prepared);

        if (!($prepared['ok'] ?? false)) {
            echo $this->t('updates_prepared_blocked'), "\n";
        }
    }

    /** @param array<string,mixed> $prepared */
    private function showPlugins(array $prepared): void
    {
        foreach ($prepared['plugins'] ?? [] as $plugin) {
            echo '  [!] ' . $this->t('updates_plugin_item', ['name' => $plugin['name'], 'version' => $plugin['version'], 'min' => $plugin['min']]) . ' (' . $this->t($plugin['enabled'] ? 'updates_plugin_enabled' : 'updates_plugin_disabled') . ")\n";
        }
    }

    private function fail(?string $key, ?string $hint = null): int
    {
        fwrite(STDERR, $this->t((string) $key) . ($hint !== null ? "\nIf the files should go back: php bin/console {$hint}" : '') . "\n");

        return 1;
    }

    private function line(string $label, string $value): void
    {
        echo str_pad($label . ':', 11), $value, "\n";
    }

    /** @param array<string,mixed> $params */
    private function t(string $key, array $params = []): string
    {
        return $this->translator->trans($key, $params);
    }
}
