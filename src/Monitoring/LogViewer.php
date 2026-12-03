<?php

namespace App\Monitoring;

/**
 * Read-only view of the *.log files of storage/logs for the System page.
 *
 * - Only a file name from the folder listing is accepted (a fixed pattern, no paths, no symlinks), so nothing outside the folder can be read.
 * - Only the end of a file is read (TAIL_BYTES), so a huge log cannot exhaust memory.
 * - Secrets are hidden before the text leaves the server: long hex tokens (reset links), key=value secrets,
 *   Authorization headers and base64 blocks (the bodies of the logged e-mails).
 */
class LogViewer
{
    public const TAIL_BYTES = 262144;
    public const LINE_CHOICES = [100, 200, 500, 1000];
    public const LINE_MAX_CHARS = 2000;
    public const QUERY_MAX = 100;

    public function __construct(private string $directory)
    {
    }

    /** @return list<array{name:string,size:int,mtime:int}> newest first */
    public function files(): array
    {
        $root = realpath($this->directory);
        $files = [];

        if ($root === false) {
            return [];
        }

        foreach (scandir($root) ?: [] as $name) {
            $path = $root . DIRECTORY_SEPARATOR . $name;

            if (!self::validName($name) || is_link($path) || !is_file($path)) {
                continue;
            }

            $files[] = ['name' => $name, 'size' => (int) filesize($path), 'mtime' => (int) filemtime($path)];
        }

        usort($files, static fn (array $a, array $b): int => $b['mtime'] <=> $a['mtime'] ?: strcmp($a['name'], $b['name']));

        return $files;
    }

    /**
     * @return array{name:string,size:int,truncated:bool,lines:list<array{t:string,level:string}>}|null null when the file is not allowed or missing
     */
    public function read(string $name, int $lines = 200, string $query = ''): ?array
    {
        if (!self::validName($name)) {
            return null;
        }

        $root = realpath($this->directory);
        $path = $root === false ? false : realpath($root . DIRECTORY_SEPARATOR . $name);

        // realpath() resolves links: the file must still be directly inside the folder.
        if ($root === false || $path === false || dirname($path) !== $root || !is_file($path)) {
            return null;
        }

        $lines = in_array($lines, self::LINE_CHOICES, true) ? $lines : 200;
        $query = mb_substr(trim($query), 0, self::QUERY_MAX);
        $size = (int) filesize($path);
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return null;
        }

        $offset = max(0, $size - self::TAIL_BYTES);

        if ($offset > 0) {
            fseek($handle, $offset);
        }

        $chunk = (string) stream_get_contents($handle, self::TAIL_BYTES);
        fclose($handle);

        $rows = preg_split('/\r\n|\n|\r/', $chunk) ?: [];

        if ($offset > 0) {
            array_shift($rows); // the first line is cut in the middle
        }

        while ($rows !== [] && end($rows) === '') {
            array_pop($rows);
        }

        $out = [];

        foreach ($rows as $row) {
            $text = self::sanitize($row);

            if ($query !== '' && mb_stripos($text, $query) === false) {
                continue;
            }

            $out[] = ['t' => $text, 'level' => self::level($text)];
        }

        return ['name' => $name, 'size' => $size, 'truncated' => $offset > 0, 'lines' => array_slice($out, -$lines)];
    }

    public static function validName(string $name): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,80}\.log(\.\d{1,3})?$/', $name);
    }

    public static function sanitize(string $line): string
    {
        $line = mb_scrub($line, 'UTF-8');
        $line = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $line);
        $line = (string) preg_replace('/(?i)\b(authorization|proxy-authorization)\s*[:=]\s*\S+(\s+\S+)?/u', '$1: ***', $line);
        $line = (string) preg_replace('/(?i)\b(pass(?:word)?|passwd|pwd|secret|token|api[_-]?key|csrf_token)(["\']?\s*[=:]\s*["\']?)[^\s&"\',;]+/u', '$1$2***', $line);
        $line = (string) preg_replace_callback('/\b[a-f0-9]{32,}\b/i', static fn (array $m): string => substr($m[0], 0, 6) . '…', $line);
        $line = (string) preg_replace('/\b[A-Za-z0-9+\/]{60,}={0,2}(?![A-Za-z0-9+\/=])/', '[…]', $line);
        $line = (string) preg_replace('/^[A-Za-z0-9+\/]{16,}={0,2}$/', '[…]', $line); // the last, shorter line of a base64 block

        return mb_strlen($line) > self::LINE_MAX_CHARS ? mb_substr($line, 0, self::LINE_MAX_CHARS) . '…' : $line;
    }

    private static function level(string $line): string
    {
        if (preg_match('/\b(fatal|critical|emergency|alert|error|exception|failed)\b/i', $line)) {
            return 'error';
        }

        return preg_match('/\b(warning|warn|notice|deprecated)\b/i', $line) ? 'warning' : 'info';
    }
}
