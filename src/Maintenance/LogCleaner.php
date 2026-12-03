<?php

namespace App\Maintenance;

/** "Clear logs": empties the *.log files of the logs folder (the files stay, so the application keeps writing to them). */
class LogCleaner
{
    public function __construct(private string $directory)
    {
    }

    /** @return array{files:int,bytes:int} */
    public function clear(): array
    {
        $files = 0;
        $bytes = 0;
        $root = realpath($this->directory);

        if ($root === false) {
            return ['files' => 0, 'bytes' => 0];
        }

        foreach (scandir($root) ?: [] as $name) {
            $path = $root . DIRECTORY_SEPARATOR . $name;

            if (!preg_match('/\.log(\.\d+)?$/i', $name) || is_link($path) || !is_file($path)) {
                continue;
            }

            $size = (int) filesize($path);
            $handle = @fopen($path, 'w');

            if ($handle === false) {
                continue;
            }

            fclose($handle);
            $files++;
            $bytes += $size;
        }

        return ['files' => $files, 'bytes' => $bytes];
    }
}
