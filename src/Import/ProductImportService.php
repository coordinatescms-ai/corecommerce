<?php

declare(strict_types=1);

namespace App\Import;

use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\TransactionManager;

/**
 * Product import from a CSV file: upload, preview (a full check that writes nothing), import, progress, report.
 *
 * A file of thousands of rows cannot be handled by one web request (the time limit of ordinary hosting), so the work is cut
 * into steps. The file is kept in storage/imports/ (outside the web root); the table product_imports remembers the byte position
 * and the counters. A step handles rows for about STEP_SECONDS seconds, in groups of CHUNK rows: a group and its counters are saved
 * in ONE transaction, so a step that dies halfway leaves the position and the rows in agreement and the next step simply goes on.
 * The page repeats the steps until the file is finished; closing the page only pauses the import (the page offers to continue).
 * No cron is needed. The photos, the second stage, are handed over to cron when it works (ImportPhotoQueue), so the page
 * may be closed; without cron the page loads them itself.
 */
final class ProductImportService
{
    public const MAX_BYTES = 8388608;
    public const MAX_ROWS = 50000;
    public const CHUNK = 50;
    public const STEP_SECONDS = 10.0;
    /** The problems kept for the report; the counters always count all of them. */
    public const ISSUES_MAX = 2000;
    public const KEEP_DAYS = 7;
    /** An import that moved this recently blocks a new upload. */
    public const BUSY_MINUTES = 30;

    private const OPEN = ['ready', 'running'];
    private const BRANDS_KEPT = 500;
    private const DUPLICATES_KEPT = 10;
    private const VALUES_KEPT = 500;
    /** The SKUs of one product (ProductOptionService::MAX_COMBINATIONS). */
    private const GROUP_MAX = 200;

    private string $dir;

    public function __construct(private ProductRowImporter $rows, private ImportImages $images, string $dir = '', private ?ImportPhotoQueue $photos = null)
    {
        $this->dir = rtrim($dir !== '' ? $dir : STORAGE_PATH . DIRECTORY_SEPARATOR . 'imports', '/\\');
    }

    // ---------------------------------------------------------------- upload

    /**
     * Takes a CSV file: converts it to UTF-8, reads the header, counts the rows. Nothing is imported yet.
     *
     * @return array{ok: bool, error: ?string, params: array<string,scalar>, import: ?array<string,mixed>}
     */
    public function create(string $path, string $originalName, ?int $userId, ?string $userEmail): array
    {
        $this->cleanup();

        $busy = $this->busyImport();

        if ($busy !== null) {
            return $this->refuse('import_error_busy', ['id' => $busy]);
        }

        $size = @filesize($path);

        if ($size === false || $size === 0) {
            return $this->refuse('import_error_empty');
        }

        if ($size > self::MAX_BYTES) {
            return $this->refuse('import_error_file_size', ['size' => (int) (self::MAX_BYTES / 1048576)]);
        }

        $raw = (string) file_get_contents($path);
        $normalized = CsvText::normalize($raw);
        unset($raw);

        if ($normalized['text'] === null) {
            return $this->refuse((string) $normalized['error']);
        }

        $text = $normalized['text'];
        $delimiter = CsvText::delimiter($text);

        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            return $this->refuse('import_error_storage');
        }

        $this->protectDirectory();
        $this->photoFolder();
        $stored = bin2hex(random_bytes(16));
        $file = $this->path($stored);

        if (@file_put_contents($file, $text, LOCK_EX) === false) {
            return $this->refuse('import_error_storage');
        }

        @chmod($file, 0600);
        unset($text);

        $scan = $this->scan($file, $delimiter);

        if ($scan['error'] !== null) {
            @unlink($file);

            return $this->refuse($scan['error'], $scan['params']);
        }

        $summary = [
            'encoding' => $normalized['encoding'],
            'ignored_columns' => $scan['ignored'],
            'duplicates' => $scan['duplicates'],
            'duplicate_examples' => $scan['duplicate_examples'],
            'header_offset' => $scan['offset'],
            'header_line' => $scan['line'],
            'new_brands' => [],
            'new_values' => [],
            'images_rows' => 0,
        ];

        $pdo = Connection::getInstance();
        $table = Connection::getQuotedTableName('product_imports');
        $pdo->prepare("INSERT INTO {$table} (user_id, user_email, original_name, stored_name, delimiter, header, total_rows, byte_offset, line_number, summary) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([
                $userId, $userEmail, mb_substr(basename($originalName), 0, 190), $stored, $delimiter,
                json_encode($scan['header'], JSON_THROW_ON_ERROR), $scan['rows'], $scan['offset'], $scan['line'],
                json_encode($summary, JSON_THROW_ON_ERROR),
            ]);

        return ['ok' => true, 'error' => null, 'params' => [], 'import' => $this->status((int) $pdo->lastInsertId())];
    }

    /**
     * The header and a pass over the rows: how many there are, and which SKUs are repeated.
     *
     * @return array{error: ?string, params: array<string,scalar>, header: list<string>, rows: int, offset: int, line: int, ignored: list<string>, duplicates: int, duplicate_examples: list<string>}
     */
    private function scan(string $file, string $delimiter): array
    {
        $fail = static fn (string $error, array $params = []): array => ['error' => $error, 'params' => $params, 'header' => [], 'rows' => 0, 'offset' => 0, 'line' => 0, 'ignored' => [], 'duplicates' => 0, 'duplicate_examples' => []];
        $reader = new CsvReader($file, $delimiter);
        $first = $reader->next();

        if ($first === null) {
            return $fail('import_error_empty');
        }

        $header = array_map(static fn (string $name): string => CsvText::columnName($name), $first[1]);

        foreach (array_count_values(array_filter($header, static fn (string $n): bool => $n !== '')) as $name => $count) {
            if ($count > 1) {
                return $fail('import_error_duplicate_column', ['column' => (string) $name]);
            }
        }

        $skuIndex = array_search('sku', $header, true);

        if ($skuIndex === false) {
            return $fail('import_error_no_sku_column');
        }

        $offset = $reader->offset();
        $line = $reader->line();
        $rows = 0;
        $seen = [];
        $duplicates = 0;
        $examples = [];
        $groupIndex = array_search('group', $header, true);
        $group = '';
        $groups = [];

        while (($record = $reader->next()) !== null) {
            $rows++;

            // the rows of a group are one product: they must follow each other, so a part of the file can hold them all
            $next = $groupIndex === false ? '' : self::groupKey($record[1][$groupIndex] ?? '');

            if ($next !== '') {
                if ($next !== $group && isset($groups[$next])) {
                    return $fail('import_error_group_split', ['group' => trim($record[1][$groupIndex])]);
                }

                $groups[$next] = ($groups[$next] ?? 0) + 1;

                if ($groups[$next] > self::GROUP_MAX) {
                    return $fail('import_error_group_size', ['group' => trim($record[1][$groupIndex]), 'max' => self::GROUP_MAX]);
                }
            }

            $group = $next;

            if ($rows > self::MAX_ROWS) {
                return $fail('import_error_too_many_rows', ['max' => self::MAX_ROWS]);
            }

            $sku = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $record[1][$skuIndex] ?? '') ?? ''), 'UTF-8');

            if ($sku === '') {
                continue;
            }

            if (isset($seen[$sku])) {
                $duplicates++;

                if (count($examples) < self::DUPLICATES_KEPT && !in_array($sku, $examples, true)) {
                    $examples[] = $sku;
                }
            }

            $seen[$sku] = true;
        }

        $reader->close();

        if ($rows === 0) {
            return $fail('import_error_no_rows');
        }

        $known = $this->rows->columns();
        $ignored = array_values(array_filter(array_unique($header), static fn (string $n): bool => $n !== '' && !in_array($n, $known, true) && !str_starts_with($n, ImportAttributes::PREFIX) && !str_starts_with($n, ImportVariants::PREFIX)));

        return ['error' => null, 'params' => [], 'header' => $header, 'rows' => $rows, 'offset' => $offset, 'line' => $line, 'ignored' => $ignored, 'duplicates' => $duplicates, 'duplicate_examples' => $examples];
    }

    // ---------------------------------------------------------------- run

    /**
     * Turns a checked file (the preview is done) into the real import: the counters start again, the rows are written.
     *
     * @return array{ok: bool, error: ?string, import: ?array<string,mixed>}
     */
    public function start(int $id): array
    {
        $import = $this->row($id);

        if ($import === null) {
            return ['ok' => false, 'error' => 'import_error_unknown', 'import' => null];
        }

        if ($import['mode'] !== 'preview' || $import['status'] !== 'done' || !is_file($this->path((string) $import['stored_name']))) {
            return ['ok' => false, 'error' => 'import_error_not_checked', 'import' => $this->present($import)];
        }

        $summary = $this->summary($import);
        $summary['new_brands'] = [];
        $summary['new_values'] = [];
        $summary['images_rows'] = 0;
        $summary['phase'] = 'rows';

        $pdo = Connection::getInstance();
        $table = Connection::getQuotedTableName('product_imports');
        $issues = Connection::getQuotedTableName('product_import_issues');
        $photos = Connection::getQuotedTableName('product_import_images');
        $pdo->prepare("DELETE FROM {$issues} WHERE import_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM {$photos} WHERE import_id = ?")->execute([$id]);
        $pdo->prepare(
            "UPDATE {$table} SET mode = 'import', status = 'ready', processed_rows = 0, created_rows = 0, updated_rows = 0, skipped_rows = 0, failed_rows = 0, warning_rows = 0,
                    byte_offset = ?, line_number = ?, summary = ?, error = NULL, started_at = NULL, finished_at = NULL WHERE id = ?"
        )->execute([(int) ($summary['header_offset'] ?? 0), (int) ($summary['header_line'] ?? 1), json_encode($summary, JSON_THROW_ON_ERROR), $id]);

        return ['ok' => true, 'error' => null, 'import' => $this->status($id)];
    }

    /**
     * Handles the next rows of the file for about STEP_SECONDS seconds. Safe to call again and again; a second call at the same time
     * does nothing (the answer says "busy").
     *
     * @return array<string,mixed>|null the state of the import; null = there is no such import
     */
    public function step(int $id): ?array
    {
        $pdo = Connection::getInstance();
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute(['corecommerce_import_' . $id]);

        if ((int) $lock->fetchColumn() !== 1) {
            $state = $this->status($id);

            return $state === null ? null : $state + ['busy' => true];
        }

        try {
            return $this->run($id);
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute(['corecommerce_import_' . $id]);
        }
    }

    /** @return array<string,mixed>|null */
    private function run(int $id): ?array
    {
        $import = $this->row($id);

        if ($import === null) {
            return null;
        }

        if (!in_array($import['status'], self::OPEN, true)) {
            return $this->present($import);
        }

        $file = $this->path((string) $import['stored_name']);

        if ($import['mode'] === 'import' && ($this->summary($import)['phase'] ?? 'rows') === 'images') {
            return $this->runImages($id, $import);
        }

        if (!is_file($file)) {
            $this->markFailed($id, 'import_error_file_gone');

            return $this->status($id);
        }

        $pdo = Connection::getInstance();
        $table = Connection::getQuotedTableName('product_imports');
        $issues = Connection::getQuotedTableName('product_import_issues');
        $pdo->prepare("UPDATE {$table} SET status = 'running', started_at = COALESCE(started_at, NOW()), error = NULL WHERE id = ?")->execute([$id]);

        $dry = $import['mode'] === 'preview';
        $header = (array) json_decode((string) $import['header'], true);
        $summary = $this->summary($import);
        $stored = $pdo->prepare("SELECT COUNT(*) FROM {$issues} WHERE import_id = ?");
        $stored->execute([$id]);
        $storedIssues = (int) $stored->fetchColumn();

        $reader = new CsvReader($file, (string) $import['delimiter'], (int) $import['byte_offset'], (int) $import['line_number']);
        $groupIndex = array_search('group', $header, true);
        $groupOf = static fn (array $record): string => $groupIndex === false ? '' : self::groupKey($record[1][$groupIndex] ?? '');
        $pending = null;
        $deadline = microtime(true) + self::STEP_SECONDS;
        $finished = false;

        try {
            while (true) {
                $batch = $pending === null ? [] : [$pending];
                $pending = null;

                while (count($batch) < self::CHUNK && ($record = $reader->next()) !== null) {
                    $batch[] = $record;
                }

                if ($batch === []) {
                    $finished = true;
                    break;
                }

                $offset = $reader->offset();
                $line = $reader->line();
                $full = count($batch) >= self::CHUNK;

                // a group is never cut in two: take the rest of it; the first row after it waits for the next part
                if ($full && ($group = $groupOf($batch[count($batch) - 1])) !== '') {
                    while (($record = $reader->next()) !== null) {
                        if ($groupOf($record) !== $group) {
                            $pending = $record;
                            break;
                        }

                        $batch[] = $record;
                        $offset = $reader->offset();
                        $line = $reader->line();
                    }
                }

                $outcome = TransactionManager::transaction(fn (): array => $this->applyBatch($id, $batch, $header, $dry, $offset, $line, $summary, $storedIssues));
                $summary = $outcome['summary'];
                $storedIssues = $outcome['issues'];

                if (!$full) {
                    $finished = true;
                    break;
                }

                if (microtime(true) >= $deadline) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            // The group that was being written is rolled back together with its position: the next step repeats it.
            error_log('Product import #' . $id . ': ' . $e->getMessage());
            $pdo->prepare("UPDATE {$table} SET error = ? WHERE id = ?")->execute(['import_error_step_failed', $id]);

            throw $e;
        } finally {
            $reader->close();
        }

        if ($finished && !$dry && $this->images->pending($id) > 0) {
            // The rows are in; the photos of the "images" column are the second stage (one photo at a time, in the next steps).
            $summary['phase'] = 'images';
            $pdo->prepare("UPDATE {$table} SET summary = ? WHERE id = ?")->execute([json_encode($summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $id]);
            @unlink($file);
            $this->handOver($id);

            return $this->status($id);
        }

        if ($finished) {
            $pdo->prepare("UPDATE {$table} SET status = 'done', finished_at = NOW() WHERE id = ?")->execute([$id]);

            // The file of a finished import is not needed any more; the file of a preview is kept for the import itself.
            if (!$dry) {
                @unlink($file);
            }
        }

        return $this->status($id);
    }

    /**
     * The second stage of an import: the photos. One photo at a time for about STEP_SECONDS seconds; a photo that failed becomes a
     * warning of its row (the product itself is already imported).
     *
     * @param array<string,mixed> $import
     * @return array<string,mixed>|null
     */
    private function runImages(int $id, array $import): ?array
    {
        $pdo = Connection::getInstance();
        $table = Connection::getQuotedTableName('product_imports');
        $issues = Connection::getQuotedTableName('product_import_issues');
        $pdo->prepare("UPDATE {$table} SET status = 'running', error = NULL, updated_at = NOW() WHERE id = ? AND status IN ('ready', 'running')")->execute([$id]);

        $deadline = microtime(true) + self::STEP_SECONDS;
        $stored = $pdo->prepare("SELECT COUNT(*) FROM {$issues} WHERE import_id = ?");
        $stored->execute([$id]);
        $count = (int) $stored->fetchColumn();
        $insert = $pdo->prepare("INSERT INTO {$issues} (import_id, line_number, sku, level, column_name, code, params) VALUES (?, ?, ?, 'warning', 'images', ?, ?)");

        // one photo per round: its warning is saved at once, and "Cancel" (which may come from another request) stops the work
        do {
            foreach ($this->images->work($id, 0.0) as $failure) {
                if ($count >= self::ISSUES_MAX) {
                    break;
                }

                $insert->execute([$id, $failure['line'], $failure['sku'], $failure['code'], mb_substr(json_encode($failure['params'], JSON_UNESCAPED_UNICODE) ?: '', 0, 500)]);
                $count++;
            }

            $current = $this->row($id);
        } while ($current !== null && in_array($current['status'], self::OPEN, true) && $this->images->pending($id) > 0 && microtime(true) < $deadline);

        if ($this->images->pending($id) === 0) {
            $pdo->prepare("UPDATE {$table} SET status = 'done', finished_at = NOW() WHERE id = ? AND status IN ('ready', 'running')")->execute([$id]);
            @unlink($this->path((string) $import['stored_name']));
        }

        return $this->status($id);
    }

    /** True while cron can load photos without an open page. */
    public function backgroundReady(): bool
    {
        return $this->photos?->available() ?? false;
    }

    /** Gives the photo stage of a running import to cron, when cron works. Safe to call again and again. */
    private function handOver(int $id): void
    {
        if ($this->photos === null || !$this->photos->available()) {
            return;
        }

        $import = $this->row($id);

        if ($import === null || !$this->inPhotoStage($import)) {
            return;
        }

        $summary = $this->summary($import);

        if (!($summary['background'] ?? false)) {
            $summary['background'] = true;
            $table = Connection::getQuotedTableName('product_imports');
            Connection::getInstance()->prepare("UPDATE {$table} SET summary = ? WHERE id = ?")->execute([json_encode($summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $id]);
        }

        $this->photos->ensure($id);
    }

    /** @param array<string,mixed> $import */
    private function inPhotoStage(array $import): bool
    {
        return $import['mode'] === 'import' && in_array($import['status'], self::OPEN, true) && ($this->summary($import)['phase'] ?? 'rows') === 'images';
    }

    /**
     * The imports whose photos were given to cron: all unfinished ones and the last finished one (its failed photos are still
     * of interest). Calling it also repairs a lost job.
     *
     * @return list<array<string,mixed>>
     */
    public function background(): array
    {
        $table = Connection::getQuotedTableName('product_imports');
        $rows = Connection::getInstance()->query("SELECT * FROM {$table} WHERE mode = 'import' ORDER BY id DESC LIMIT 50")->fetchAll(\PDO::FETCH_ASSOC);
        $list = [];
        $finished = false;

        foreach ($rows as $row) {
            if (!($this->summary($row)['background'] ?? false)) {
                continue;
            }

            if ($this->inPhotoStage($row)) {
                $this->handOver((int) $row['id']);
                $list[] = $this->present($row);
            } elseif ($row['status'] === 'done' && !$finished) {
                $finished = true;
                $list[] = $this->present($row);
            }
        }

        return $list;
    }

    /**
     * One group of rows and its counters, inside the caller's transaction.
     *
     * @param list<array{0: int, 1: list<string>}> $batch
     * @param list<string> $header
     * @param array<string,mixed> $summary
     * @return array{summary: array<string,mixed>, issues: int}
     */
    private function applyBatch(int $id, array $batch, array $header, bool $dry, int $offset, int $line, array $summary, int $storedIssues): array
    {
        $pdo = Connection::getInstance();
        $table = Connection::getQuotedTableName('product_imports');
        $issues = Connection::getQuotedTableName('product_import_issues');
        $insert = $pdo->prepare("INSERT INTO {$issues} (import_id, line_number, sku, level, column_name, code, params) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $count = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0, 'warning' => 0];
        $brands = (array) ($summary['new_brands'] ?? []);
        $values = (array) ($summary['new_values'] ?? []);

        foreach ($this->results($id, $batch, $header, $dry) as [$lineNumber, $result]) {

            $count[$result['status']]++;

            if ($result['warnings'] !== [] && $result['status'] !== 'failed') {
                $count['warning']++;
            }

            if ($result['new_brand'] !== null && count($brands) < self::BRANDS_KEPT) {
                $brands[mb_strtolower($result['new_brand'], 'UTF-8')] = $result['new_brand'];
            }

            foreach ($result['new_values'] ?? [] as $value) {
                if (count($values) < self::VALUES_KEPT) {
                    $values[mb_strtolower($value, 'UTF-8')] ??= $value;
                }
            }

            if ($result['images']) {
                $summary['images_rows'] = (int) ($summary['images_rows'] ?? 0) + 1;
            }

            foreach (['error' => $result['errors'], 'warning' => $result['status'] === 'failed' ? [] : $result['warnings']] as $level => $list) {
                foreach ($list as $issue) {
                    if ($storedIssues >= self::ISSUES_MAX) {
                        break 2;
                    }

                    $params = $issue['params'] === [] ? null : mb_substr(json_encode($issue['params'], JSON_UNESCAPED_UNICODE) ?: '', 0, 500);
                    $insert->execute([$id, $lineNumber, $result['sku'], $level, $issue['column'], $issue['code'], $params]);
                    $storedIssues++;
                }
            }
        }

        $summary['new_brands'] = $brands;
        $summary['new_values'] = $values;
        $pdo->prepare(
            "UPDATE {$table} SET processed_rows = processed_rows + ?, created_rows = created_rows + ?, updated_rows = updated_rows + ?, skipped_rows = skipped_rows + ?,
                    failed_rows = failed_rows + ?, warning_rows = warning_rows + ?, byte_offset = ?, line_number = ?, summary = ? WHERE id = ?"
        )->execute([count($batch), $count['created'], $count['updated'], $count['skipped'], $count['failed'], $count['warning'], $offset, $line, json_encode($summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $id]);

        return ['summary' => $summary, 'issues' => $storedIssues];
    }

    /**
     * Rows one by one, consecutive rows with the same "group" together.
     *
     * @param list<array{0: int, 1: list<string>}> $batch
     * @param list<string> $header
     * @return list<array{0: int, 1: array<string,mixed>}> [line number, result of the row]
     */
    private function results(int $id, array $batch, array $header, bool $dry): array
    {
        $units = [];
        $last = '';

        foreach ($batch as [$lineNumber, $cells]) {
            [$row, $overflow] = $this->assoc($header, $cells);
            $group = self::groupKey($row['group'] ?? '');

            if ($group !== '' && $group === $last) {
                $units[count($units) - 1][] = [$lineNumber, $row, $overflow];
            } else {
                $units[] = [[$lineNumber, $row, $overflow]];
            }

            $last = $group;
        }

        $out = [];

        foreach ($units as $unit) {
            $mismatch = in_array(true, array_column($unit, 2), true);

            if ($mismatch) {
                foreach ($unit as [$lineNumber, $row, $overflow]) {
                    $out[] = [$lineNumber, ['status' => 'failed', 'sku' => mb_substr(trim($row['sku'] ?? ''), 0, 64), 'errors' => [['column' => '', 'code' => $overflow ? 'import_error_columns_mismatch' : 'import_error_group_failed', 'params' => []]], 'warnings' => [], 'new_brand' => null, 'images' => false]];
                }
            } elseif (self::groupKey($unit[0][1]['group'] ?? '') === '') {
                $out[] = [$unit[0][0], $this->rows->process($unit[0][1], $dry, $id, $unit[0][0])];
            } else {
                foreach ($this->rows->processGroup(array_column($unit, 1), $dry, $id, array_column($unit, 0)) as $i => $result) {
                    $out[] = [$unit[$i][0], $result];
                }
            }
        }

        return $out;
    }

    private static function groupKey(string $value): string
    {
        return mb_strtolower(trim($value), 'UTF-8');
    }

    /**
     * @param list<string> $header
     * @param list<string> $cells
     * @return array{0: array<string,string>, 1: bool} [known columns => text, more filled cells than the header has columns]
     */
    private function assoc(array $header, array $cells): array
    {
        $row = [];
        $overflow = false;

        $known = $this->rows->columns();

        foreach ($cells as $index => $value) {
            $name = $header[$index] ?? null;

            if ($name === null) {
                $overflow = $overflow || trim($value) !== '';

                continue;
            }

            // an unknown attribute column is kept: its filled cells are errors of their rows, not silently ignored
            if (in_array($name, $known, true) || str_starts_with($name, ImportAttributes::PREFIX) || str_starts_with($name, ImportVariants::PREFIX)) {
                $row[$name] = CsvText::decodeCell($value);
            }
        }

        return [$row, $overflow];
    }

    // ---------------------------------------------------------------- state

    /** Stops the import (or throws away a checked file): nothing more is written; what was imported stays. */
    public function discard(int $id): bool
    {
        $import = $this->row($id);

        if ($import === null || !(in_array($import['status'], self::OPEN, true) || ($import['mode'] === 'preview' && $import['status'] === 'done'))) {
            return false;
        }

        $table = Connection::getQuotedTableName('product_imports');
        Connection::getInstance()->prepare("UPDATE {$table} SET status = 'cancelled', finished_at = NOW() WHERE id = ?")->execute([$id]);
        @unlink($this->path((string) $import['stored_name']));

        return true;
    }

    /** @return array<string,mixed>|null */
    public function status(int $id): ?array
    {
        $row = $this->row($id);

        return $row === null ? null : $this->present($row);
    }

    /** The import that waits for the person: running, uploaded, or checked and not started yet. @return array<string,mixed>|null */
    public function open(): ?array
    {
        $table = Connection::getQuotedTableName('product_imports');
        $rows = Connection::getInstance()->query("SELECT * FROM {$table} WHERE status IN ('ready', 'running') OR (mode = 'preview' AND status = 'done') ORDER BY id DESC")->fetchAll(\PDO::FETCH_ASSOC);
        $background = $this->backgroundReady();

        foreach ($rows as $row) {
            if ($background && $this->inPhotoStage($row)) {
                $this->handOver((int) $row['id']);

                continue;
            }

            return $this->present($row);
        }

        return null;
    }

    /** @return list<array<string,mixed>> the latest imports, newest first */
    public function history(int $limit = 5): array
    {
        $table = Connection::getQuotedTableName('product_imports');
        $rows = Connection::getInstance()->query("SELECT * FROM {$table} ORDER BY id DESC LIMIT " . max(1, min($limit, 50)))->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(fn (array $row): array => $this->present($row), $rows);
    }

    /**
     * The problems of an import: the next ones after $afterId.
     *
     * @return list<array{id: int, line: int, sku: string, level: string, column: string, code: string, params: array<string,scalar>}>
     */
    public function issues(int $id, int $afterId = 0, int $limit = 50, ?string $column = null): array
    {
        $table = Connection::getQuotedTableName('product_import_issues');
        $stmt = Connection::getInstance()->prepare("SELECT id, line_number, sku, level, column_name, code, params FROM {$table} WHERE import_id = ? AND id > ?" . ($column !== null ? ' AND column_name = ?' : '') . " ORDER BY id LIMIT " . max(1, min($limit, 1000)));
        $stmt->execute($column !== null ? [$id, $afterId, $column] : [$id, $afterId]);
        $list = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $list[] = [
                'id' => (int) $row['id'], 'line' => (int) $row['line_number'], 'sku' => (string) $row['sku'], 'level' => (string) $row['level'],
                'column' => (string) $row['column_name'], 'code' => (string) $row['code'], 'params' => (array) json_decode((string) ($row['params'] ?? ''), true),
            ];
        }

        return $list;
    }

    // ---------------------------------------------------------------- internals

    /** @return array<string,mixed> */
    private function present(array $row): array
    {
        $summary = $this->summary($row);
        $status = (string) $row['status'];
        $mode = (string) $row['mode'];
        $brands = array_values((array) ($summary['new_brands'] ?? []));
        $values = array_values((array) ($summary['new_values'] ?? []));

        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['original_name'],
            'user' => $row['user_email'],
            'mode' => $mode,
            'status' => $status,
            'active' => in_array($status, self::OPEN, true),
            'checked' => $mode === 'preview' && $status === 'done',
            'created_at' => (string) $row['created_at'],
            'finished_at' => $row['finished_at'],
            'total' => (int) $row['total_rows'],
            'processed' => (int) $row['processed_rows'],
            'created' => (int) $row['created_rows'],
            'updated' => (int) $row['updated_rows'],
            'skipped' => (int) $row['skipped_rows'],
            'failed' => (int) $row['failed_rows'],
            'warnings' => (int) $row['warning_rows'],
            'error' => $row['error'],
            'encoding' => (string) ($summary['encoding'] ?? ''),
            'ignored_columns' => (array) ($summary['ignored_columns'] ?? []),
            'duplicates' => (int) ($summary['duplicates'] ?? 0),
            'duplicate_examples' => (array) ($summary['duplicate_examples'] ?? []),
            'new_brands' => array_slice($brands, 0, 20),
            'new_brands_count' => count($brands),
            'new_values' => array_slice($values, 0, 20),
            'new_values_count' => count($values),
            'images_rows' => (int) ($summary['images_rows'] ?? 0),
            'phase' => (string) ($summary['phase'] ?? 'rows'),
            'queued' => (bool) ($summary['background'] ?? false),
            'background_ready' => $ready = $this->backgroundReady(),
            // true = cron is loading the photos right now, the page may be closed
            'background' => $ready && (bool) ($summary['background'] ?? false) && $this->inPhotoStage($row),
            'photos' => $mode === 'import' && (int) ($summary['images_rows'] ?? 0) > 0
                ? $this->images->counts((int) $row['id'])
                : ['total' => 0, 'pending' => 0, 'done' => 0, 'skipped' => 0, 'failed' => 0],
        ];
    }

    /** @return array<string,mixed> */
    private function summary(array $row): array
    {
        return (array) json_decode((string) ($row['summary'] ?? ''), true);
    }

    /** @return array<string,mixed>|null */
    private function row(int $id): ?array
    {
        $table = Connection::getQuotedTableName('product_imports');
        $stmt = Connection::getInstance()->prepare("SELECT * FROM {$table} WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    private function markFailed(int $id, string $code): void
    {
        $table = Connection::getQuotedTableName('product_imports');
        Connection::getInstance()->prepare("UPDATE {$table} SET status = 'failed', error = ?, finished_at = NOW() WHERE id = ? AND status IN ('ready', 'running')")->execute([$code, $id]);
    }

    /**
     * The id of an import that is being written right now (it moved within BUSY_MINUTES): a new upload must wait for it.
     * Every other unfinished import (an upload nobody went on with, a checked file) is dropped by the new upload.
     */
    private function busyImport(): ?int
    {
        $pdo = Connection::getInstance();
        $table = Connection::getQuotedTableName('product_imports');
        // Photos that cron loads do not stand in the way of a new file, and they are not dropped by it.
        $background = $this->backgroundReady();
        $recent = $pdo->query("SELECT * FROM {$table} WHERE mode = 'import' AND status IN ('ready', 'running') AND updated_at > DATE_SUB(NOW(), INTERVAL " . self::BUSY_MINUTES . ' MINUTE) ORDER BY id DESC')->fetchAll(\PDO::FETCH_ASSOC);

        foreach ($recent as $row) {
            if (!($background && $this->inPhotoStage($row))) {
                return (int) $row['id'];
            }
        }

        $others = $pdo->query("SELECT * FROM {$table} WHERE status IN ('ready', 'running') OR (mode = 'preview' AND status = 'done')")->fetchAll(\PDO::FETCH_ASSOC);

        foreach ($others as $row) {
            // handed to cron earlier: it waits for cron (or for "Continue"), it is not thrown away
            if ($this->inPhotoStage($row) && ($background || ($this->summary($row)['background'] ?? false))) {
                continue;
            }

            $this->discard((int) $row['id']);
        }

        return null;
    }

    /** Imports older than KEEP_DAYS go with their files. */
    private function cleanup(): void
    {
        $pdo = Connection::getInstance();
        $table = Connection::getQuotedTableName('product_imports');
        $old = $pdo->query("SELECT id, stored_name FROM {$table} WHERE updated_at < DATE_SUB(NOW(), INTERVAL " . self::KEEP_DAYS . ' DAY)')->fetchAll(\PDO::FETCH_ASSOC);

        foreach ($old as $row) {
            @unlink($this->path((string) $row['stored_name']));
            $pdo->prepare("DELETE FROM {$table} WHERE id = ?")->execute([$row['id']]);
        }
    }

    private function path(string $stored): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . preg_replace('/[^a-f0-9]/', '', $stored) . '.csv';
    }

    /** The folder for photo files named in the CSV (created empty; closed to the web like the import folder). */
    private function photoFolder(): void
    {
        $dir = ImportImages::folder();

        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }

        if (!is_file($dir . DIRECTORY_SEPARATOR . '.htaccess')) {
            @file_put_contents($dir . DIRECTORY_SEPARATOR . '.htaccess', "Require all denied\n");
        }
    }

    /** The folder is outside the web root; these two files keep it closed on a server that is set up differently. */
    private function protectDirectory(): void
    {
        if (!is_file($this->dir . DIRECTORY_SEPARATOR . 'index.html')) {
            @file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'index.html', '');
        }

        if (!is_file($this->dir . DIRECTORY_SEPARATOR . '.htaccess')) {
            @file_put_contents($this->dir . DIRECTORY_SEPARATOR . '.htaccess', "Require all denied\n");
        }
    }

    /**
     * @param array<string,scalar> $params
     * @return array{ok: bool, error: string, params: array<string,scalar>, import: null}
     */
    private function refuse(string $error, array $params = []): array
    {
        return ['ok' => false, 'error' => $error, 'params' => $params, 'import' => null];
    }
}
