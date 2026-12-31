<?php

declare(strict_types=1);

namespace App\Admin\Controllers;

use App\Import\CsvText;
use App\Import\ProductExporter;
use App\Import\ProductImportService;
use App\Import\ProductRowImporter;
use App\Services\CategoryService;
use App\Services\ProductService;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

/**
 * Product import from a CSV file (the block of the products page). The page uploads the file, asks for the preview,
 * then repeats "step" until the file is finished. Every answer is JSON, except the two downloads.
 */
class ProductImportController extends BaseController
{
    private const EXTENSIONS = ['csv', 'txt', 'tsv'];

    public function upload()
    {
        $file = $this->request()->files->get('import_file');

        if (!is_array($file) || !isset($file['error']) || is_array($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
            $this->fail('import_error_file_missing');
        }

        if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE || (int) $file['size'] > ProductImportService::MAX_BYTES) {
            $this->fail('import_error_file_size', ['size' => (int) (ProductImportService::MAX_BYTES / 1048576)]);
        }

        if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            $this->fail('import_error_file_failed');
        }

        if (!in_array(strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION)), self::EXTENSIONS, true)) {
            $this->fail('import_error_file_type');
        }

        $user = Auth::user();
        $result = $this->service()->create((string) $file['tmp_name'], (string) $file['name'], isset($user['id']) ? (int) $user['id'] : null, isset($user['email']) ? (string) $user['email'] : null);

        if (!$result['ok']) {
            $this->fail((string) $result['error'], $result['params']);
        }

        $this->json(['ok' => true, 'import' => $this->present($result['import'])]);
    }

    /** The import that is waiting for the person (to continue it or to start it) and the latest ones. */
    public function state()
    {
        $open = $this->service()->open();

        $this->json([
            'ok' => true,
            'open' => $open !== null ? $this->present($open) : null,
            'background' => array_map(fn (array $import): array => $this->present($import), $this->service()->background()),
            'history' => array_map(fn (array $import): array => $this->present($import), $this->service()->history(5)),
        ]);
    }

    public function start($id)
    {
        $result = $this->service()->start($this->id($id));

        if (!$result['ok']) {
            $this->fail((string) $result['error']);
        }

        $this->json(['ok' => true, 'import' => $this->present($result['import'])]);
    }

    public function step($id)
    {
        // A step is long: it must not hold the session (other admin pages wait for it) and it ends even if the page is closed.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        ignore_user_abort(true);
        @set_time_limit((int) ProductImportService::STEP_SECONDS + 50);

        try {
            $state = $this->service()->step($this->id($id));
        } catch (\Throwable $e) {
            error_log('Product import step: ' . $e->getMessage());
            $this->fail('import_error_step_failed', [], 500);
        }

        if ($state === null) {
            $this->fail('import_error_unknown', [], 404);
        }

        $this->json(['ok' => true, 'busy' => (bool) ($state['busy'] ?? false), 'import' => $this->present($state)]);
    }

    public function discard($id)
    {
        if (!$this->service()->discard($this->id($id))) {
            $this->fail('import_error_unknown', [], 404);
        }

        $this->json(['ok' => true]);
    }

    /** The first problems of an import, for the page. */
    public function issues($id)
    {
        $import = $this->service()->status($this->id($id));

        if ($import === null) {
            $this->fail('import_error_unknown', [], 404);
        }

        $list = [];

        $photosOnly = $this->request()->query->string('column') === 'images';

        foreach ($this->service()->issues((int) $import['id'], 0, 30, $photosOnly ? 'images' : null) as $issue) {
            $list[] = ['line' => $issue['line'], 'sku' => $issue['sku'], 'level' => $issue['level'], 'column' => $issue['column'], 'message' => $this->t($issue['code'], $issue['params'])];
        }

        $this->json(['ok' => true, 'issues' => $list, 'total' => $import['failed'] + $import['warnings'] + $import['photos']['failed']]);
    }

    /** All problems of an import as a CSV file (the report to correct the file by). */
    public function issuesDownload($id)
    {
        $import = $this->service()->status($this->id($id));

        if ($import === null) {
            $this->notFound();

            return;
        }

        $rows = [[$this->t('import_col_line'), $this->t('import_col_sku'), $this->t('import_col_type'), $this->t('import_col_column'), $this->t('import_col_message')]];
        $after = 0;

        do {
            $chunk = $this->service()->issues((int) $import['id'], $after, 1000);

            foreach ($chunk as $issue) {
                $rows[] = [(string) $issue['line'], $issue['sku'], $this->t($issue['level'] === 'error' ? 'import_level_error' : 'import_level_warning'), $issue['column'], $this->t($issue['code'], $issue['params'])];
                $after = $issue['id'];
            }
        } while (count($chunk) === 1000);

        $this->download('product-import-' . (int) $import['id'] . '-report.csv', CsvText::encode($rows, $this->delimiter()));
    }

    /**
     * The products of the list (with its search and category filter) in the format of the import. One CSV file,
     * or a ZIP of CSV files when the catalogue is larger than one import takes.
     */
    public function export()
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        @set_time_limit(0);

        $search = mb_substr(trim($this->request()->query->string('q')), 0, 100);
        $category = $this->request()->query->string('category');
        $categoryIds = null;

        if ($category === 'none') {
            $categoryIds = [];
        } elseif (ctype_digit($category) && (int) $category > 0) {
            $categoryIds = array_keys($this->make(CategoryService::class)->descendantIds((int) $category));
        }

        $files = [];

        try {
            $files = $this->make(ProductExporter::class)->export(
                $this->make(ProductService::class)->ids($search, $categoryIds),
                $this->delimiter(),
                (string) \CoreCommerce\Core\Application::getInstance()->getConfig('app.url')
            );
            $name = 'products-' . date('Y-m-d');

            if (count($files) === 1) {
                $this->send($name . '.csv', 'text/csv; charset=utf-8', $files[0]);
            } elseif (!class_exists(\ZipArchive::class)) {
                Flash::add('error', 'export_error_zip');
                $this->redirect('/admin/products');
            } else {
                $zipPath = (string) tempnam(sys_get_temp_dir(), 'ccexp');
                $zip = new \ZipArchive();
                $zip->open($zipPath, \ZipArchive::OVERWRITE);

                foreach ($files as $i => $file) {
                    $zip->addFile($file, $name . '-' . ($i + 1) . '.csv');
                }

                $zip->close();
                $files[] = $zipPath;
                $this->send($name . '.zip', 'application/zip', $zipPath);
            }
        } finally {
            foreach ($files as $file) {
                @unlink($file);
            }
        }

        // exit inside the try would skip the finally block above
        exit;
    }

    private function send(string $name, string $type, string $path): void
    {
        header('Content-Type: ' . $type);
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . filesize($path));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        readfile($path);
    }

    /** A file with the columns and two example rows, in the delimiter and the decimal sign the spreadsheet of this language expects. */
    public function template()
    {
        $delimiter = $this->delimiter();
        $comma = $delimiter === ';';
        $price = static fn (string $value): string => $comma ? str_replace('.', ',', $value) : $value;

        $examples = [
            ['sku' => 'EX-HEAD-001', 'name' => $this->t('import_example_name_1'), 'price' => $price('59.90'), 'old_price' => $price('79.90'), 'stock' => '25', 'cost' => $price('35.00'),
                'brand' => $this->t('import_example_brand'), 'description' => $this->t('import_example_description_1'), 'weight' => $price('0.25'), 'length' => '18', 'width' => '16', 'height' => '8'],
            ['sku' => 'EX-CABLE-001', 'name' => $this->t('import_example_name_2'), 'price' => $price('9.50'), 'stock' => '120', 'cost' => $price('4.20'), 'brand' => $this->t('import_example_brand'), 'weight' => $price('0.05')],
        ];
        // the columns of the other languages of the shop are at the end, empty in the examples
        $columns = $this->make(ProductRowImporter::class)->columns();
        $rows = [$columns];

        foreach ($examples as $example) {
            $rows[] = array_map(static fn (string $column): string => $example[$column] ?? '', $columns);
        }

        $this->download('product-import-template.csv', CsvText::encode($rows, $delimiter));
    }

    /** ";" where a language writes the decimal sign as a comma (then a spreadsheet splits the columns at ";"), otherwise ",". */
    private function delimiter(): string
    {
        $locale = (string) $this->make('translator')->getLocale();

        if (class_exists(\NumberFormatter::class)) {
            $formatter = new \NumberFormatter($locale, \NumberFormatter::DECIMAL);

            return $formatter->getSymbol(\NumberFormatter::DECIMAL_SEPARATOR_SYMBOL) === ',' ? ';' : ',';
        }

        return $locale === 'en' ? ',' : ';';
    }

    private function download(string $name, string $content): void
    {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        echo $content;
        exit;
    }

    /**
     * @param array<string,mixed> $import
     * @return array<string,mixed>
     */
    private function present(array $import): array
    {
        $import['error_message'] = $import['error'] !== null ? $this->t((string) $import['error']) : null;

        return $import;
    }

    /** @param array<string,scalar> $params */
    private function fail(string $code, array $params = [], int $status = 422): void
    {
        $this->json(['ok' => false, 'message' => $this->t($code, $params)], $status);
    }

    private function id(mixed $raw): int
    {
        return is_string($raw) && preg_match('/^[1-9]\d{0,17}$/', $raw) ? (int) $raw : 0;
    }

    /** @param array<string,scalar> $params */
    private function t(string $key, array $params = []): string
    {
        return (string) $this->make('translator')->trans($key, $params);
    }

    private function service(): ProductImportService
    {
        return $this->make(ProductImportService::class);
    }
}
