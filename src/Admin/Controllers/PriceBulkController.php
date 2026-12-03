<?php

namespace App\Admin\Controllers;

use App\PriceBulk\PriceBulkService;
use App\PriceBulk\PriceChange;
use App\Services\CategoryService;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Security\Auth;

/** Bulk change of prices (the modal window on the products page): preview, run, progress, history, rollback. */
class PriceBulkController extends BaseController
{
    public function preview()
    {
        $change = $this->parse();
        $result = $this->service()->preview($change);

        $this->json(['ok' => true] + $result + ['limit' => PriceBulkService::ASYNC_THRESHOLD]);
    }

    public function run()
    {
        $change = $this->parse();
        $user = Auth::user();
        $result = $this->service()->start($change, isset($user['id']) ? (int) $user['id'] : null, isset($user['email']) ? (string) $user['email'] : null);

        if (!$result['ok']) {
            $this->json(['ok' => false, 'message' => $this->t((string) $result['error']), 'batch' => $result['batch']], 422);
        }

        $this->json(['ok' => true, 'async' => $result['async'], 'batch' => $result['batch']]);
    }

    public function status()
    {
        $id = $this->id($this->request()->query->get('id'));
        $batch = $id > 0 ? $this->service()->status($id) : null;

        if ($batch === null) {
            $this->json(['ok' => false, 'message' => $this->t('price_bulk_error_unknown')], 404);
        }

        $this->json(['ok' => true, 'batch' => $batch]);
    }

    public function history()
    {
        $this->json(['ok' => true, 'batches' => $this->service()->history(10), 'active' => $this->service()->activeBatch()]);
    }

    public function rollback()
    {
        $id = $this->id($this->request()->post->get('id'));
        $result = $id > 0 ? $this->service()->startRollback($id) : ['ok' => false, 'error' => 'price_bulk_error_unknown', 'batch' => null, 'async' => false];

        if (!$result['ok']) {
            $this->json(['ok' => false, 'message' => $this->t((string) $result['error']), 'batch' => $result['batch']], 422);
        }

        $this->json(['ok' => true, 'async' => $result['async'], 'batch' => $result['batch']]);
    }

    /** The form -> a validated PriceChange (a JSON answer with the messages of the fields when it is wrong). */
    private function parse(): PriceChange
    {
        $categories = $this->make(CategoryService::class);
        $result = PriceChange::fromInput($this->request()->post->all(), function (array $ids) use ($categories): array {
            $all = [];

            foreach ($ids as $id) {
                $all += $categories->descendantIds((int) $id);
            }

            return array_map('intval', array_keys($all));
        });

        if ($result['change'] === null) {
            $messages = [];

            foreach ($result['errors'] as $field => [$key, $params]) {
                $messages[$field] = $this->t($key, $params);
            }

            $this->json(['ok' => false, 'errors' => $messages, 'message' => reset($messages) ?: $this->t('price_bulk_error_generic')], 422);
        }

        return $result['change'];
    }

    private function id(mixed $raw): int
    {
        return is_string($raw) && preg_match('/^[1-9]\d{0,17}$/', $raw) ? (int) $raw : 0;
    }

    private function t(string $key, array $params = []): string
    {
        return (string) $this->make('translator')->trans($key, $params);
    }

    private function service(): PriceBulkService
    {
        return $this->make(PriceBulkService::class);
    }
}
