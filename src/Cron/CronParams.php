<?php

namespace App\Cron;

/** The "Parameters (JSON)" of a task: optional, a JSON object such as {"days": 30}; the script reads it with ScriptRunner::params(). */
final class CronParams
{
    public const MAX_LENGTH = 2000;

    /** @return array{value:?string,error:?string} value is null when empty; error is a translation key */
    public static function parse(string $text): array
    {
        $text = trim($text);

        if ($text === '') {
            return ['value' => null, 'error' => null];
        }

        if (mb_strlen($text) > self::MAX_LENGTH) {
            return ['value' => null, 'error' => 'error_cron_params_long'];
        }

        try {
            $decoded = json_decode($text, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return ['value' => null, 'error' => 'error_cron_params_json'];
        }

        // a JSON object (or an empty list) only: "5" or "text" is no set of parameters
        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            return ['value' => null, 'error' => 'error_cron_params_object'];
        }

        return ['value' => $decoded === [] ? null : json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'error' => null];
    }

    /** @return array<string,mixed> */
    public static function decode(?string $stored): array
    {
        $decoded = is_string($stored) && $stored !== '' ? json_decode($stored, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * The parameters as the options of a registered task: text values.
     *
     * @param array<string,mixed> $params
     * @return array<string,string>
     */
    public static function options(array $params): array
    {
        $options = [];

        foreach ($params as $key => $value) {
            $options[(string) $key] = is_bool($value) ? ($value ? '1' : '0') : (is_scalar($value) ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE));
        }

        return $options;
    }
}
