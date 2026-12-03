<?php

namespace App\Plugins;

/**
 * Version of the shop core. A plugin's `requires_core` is the lowest core version it works with.
 *
 * The version lives in `version.json` in the project root (the release tool and the updater change that one file);
 * CURRENT is only the fallback when the file is missing or broken.
 */
final class CoreVersion
{
    public const CURRENT = '1.0.0';
    public const PATTERN = '/^\d{1,4}\.\d{1,4}\.\d{1,4}$/';

    /** @var array{version:string,released_at:?string}|null */
    private static ?array $info = null;

    public static function current(): string
    {
        return self::info()['version'];
    }

    /** Release date (Y-m-d) of the installed version, null when unknown. */
    public static function releasedAt(): ?string
    {
        return self::info()['released_at'];
    }

    /** @return array{version:string,released_at:?string} */
    private static function info(): array
    {
        if (self::$info !== null) {
            return self::$info;
        }

        $info = ['version' => self::CURRENT, 'released_at' => null];
        $file = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'version.json';
        $raw = is_file($file) && filesize($file) < 4096 ? file_get_contents($file) : false;
        $data = is_string($raw) ? json_decode($raw, true, 4) : null;

        if (is_array($data) && is_string($data['version'] ?? null) && preg_match(self::PATTERN, $data['version'])) {
            $info['version'] = $data['version'];
            $date = $data['released_at'] ?? null;
            $info['released_at'] = is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $date : null;
        }

        return self::$info = $info;
    }
}
