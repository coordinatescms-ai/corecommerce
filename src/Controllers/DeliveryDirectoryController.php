<?php

namespace App\Controllers;

use App\Delivery\CarrierRegistry;
use App\Delivery\DirectoryService;
use App\Delivery\Exceptions\TemporaryCarrierException;
use App\Services\DeliveryMethodService;
use CoreCommerce\Controllers\BaseController;

/**
 * Search in the lists of a carrier (cities, warehouses) for the checkout. The browser never names a carrier or a list itself: it names a delivery method and
 * one of its destination fields, and only the fields the carrier declares as "directory" can be asked.
 *   GET /delivery/directory?method=<id>&field=<key>&q=<text>&ctx=<value of the field it depends on>
 */
class DeliveryDirectoryController extends BaseController
{
    public function search()
    {
        $input = $this->request()->query;
        $method = $input->digits('method', 0, 9);
        $key = $input->string('field');
        $query = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $input->string('q')) ?? ''), 0, 60);
        $ctx = mb_substr($input->string('ctx'), 0, 64);

        $row = $method > 0 ? $this->make(DeliveryMethodService::class)->find($method) : null;

        if ($row === null || !$row['is_enabled'] || !$row['carrier_available']) {
            $this->json(['items' => []], 404);
        }

        $field = null;

        foreach ($this->make(CarrierRegistry::class)->get($row['carrier'])->destinationFields() as $candidate) {
            if ($candidate->key === $key && $candidate->type === 'directory' && $candidate->directory !== null) {
                $field = $candidate;
            }
        }

        if ($field === null) {
            $this->json(['items' => []], 404);
        }

        $context = [];

        if ($field->dependsOn !== null) {
            if ($ctx === '') {
                $this->json(['items' => []]);
            }

            $context[$field->dependsOn] = $ctx;
        }

        try {
            $items = $this->make(DirectoryService::class)->search($row['carrier'], $field->directory, $query, $context);
        } catch (TemporaryCarrierException $e) {
            error_log('Directory is unavailable: ' . $e->getMessage());
            $this->json(['items' => [], 'error' => (string) $this->make('translator')->trans('checkout_dir_error')], 503);
        } catch (\InvalidArgumentException $e) {
            $this->json(['items' => []], 422);
        }

        header('Cache-Control: private, max-age=300');
        $this->json(['items' => $items]);
    }
}
