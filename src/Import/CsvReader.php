<?php

declare(strict_types=1);

namespace App\Import;

/**
 * Reads a UTF-8 CSV file record by record and tells where it stopped, so a long file can be processed in several requests:
 * the next request opens the file again at the saved byte offset. Empty lines and lines of only empty cells are skipped.
 * "Line" is the number of the record in the file (the header is 1), the same number a spreadsheet shows when no cell has a line break.
 */
final class CsvReader
{
    /** @var resource */
    private $handle;
    private int $line;

    public function __construct(string $path, private string $delimiter, int $offset = 0, int $line = 0)
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            throw new \RuntimeException('The import file cannot be opened.');
        }

        if ($offset > 0 && fseek($handle, $offset) !== 0) {
            fclose($handle);

            throw new \RuntimeException('The import file cannot be read from the saved position.');
        }

        $this->handle = $handle;
        $this->line = $line;
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * @return array{0: int, 1: list<string>}|null [line number, cells] of the next record; null at the end of the file
     */
    public function next(): ?array
    {
        if (!is_resource($this->handle)) {
            return null;
        }

        while (($cells = fgetcsv($this->handle, 0, $this->delimiter, '"', '')) !== false) {
            $this->line++;

            if ($cells === [null]) {
                continue;
            }

            $cells = array_map(static fn (?string $cell): string => (string) $cell, $cells);

            if (trim(implode('', $cells)) === '') {
                continue;
            }

            return [$this->line, array_values($cells)];
        }

        return null;
    }

    /** Byte position after the last record that was read. */
    public function offset(): int
    {
        $position = is_resource($this->handle) ? ftell($this->handle) : false;

        return $position === false ? 0 : $position;
    }

    /** Number of the last record that was read (empty lines count, so it matches the row number of a spreadsheet). */
    public function line(): int
    {
        return $this->line;
    }

    public function close(): void
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
    }
}
