<?php

namespace App\Admin\Controllers;

use App\Delivery\TrackingService;
use App\Orders\OrderStatus;
use App\Services\OrderAdminService;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

/**
 * Orders of the admin panel. The list is a page; the card and the "new order" form are HTML fragments that the page opens in a modal
 * and submits with fetch (JSON answers), so a refused form keeps what was typed.
 */
class OrdersController extends BaseController
{
    public function index()
    {
        $service = $this->orders();
        $page = $this->request()->query->get('page', '1');

        $this->view('admin/orders/index', [
            'user' => Auth::user(),
            'data' => $service->list(
                ['q' => $this->request()->query->string('q'), 'status' => $this->request()->query->string('status')],
                is_string($page) && ctype_digit($page) && strlen($page) <= 6 ? max(1, (int) $page) : 1
            ),
            'statuses' => OrderStatus::ALL,
            'badges' => $this->badges(),
            'delivery_badges' => array_combine(\App\Delivery\TrackingStatus::ALL, array_map(fn (string $t): string => \App\Delivery\TrackingStatus::badge($t), \App\Delivery\TrackingStatus::ALL)),
        ]);
    }

    /** The empty form of a new order. */
    public function create()
    {
        $user = $this->request()->query->get('user', '');

        $this->fragment(null, $this->orders()->blank(is_string($user) && ctype_digit($user) && strlen($user) <= 18 ? (int) $user : 0), []);
    }

    /** The card of an order. */
    public function show($id)
    {
        $order = $this->orders()->find($this->id($id));

        if ($order === null) {
            http_response_code(404);
            echo $this->text('error_order_not_found');

            return;
        }

        $this->fragment($order, $this->valuesOf($order), []);
    }

    public function store()
    {
        $result = $this->orders()->create($this->request()->post->all(), Auth::id());

        if (!$result['ok']) {
            $this->failure($result);
        }

        Flash::add('success', 'flash_order_created');
        $this->json(['ok' => true, 'redirect' => '/admin/orders']);
    }

    public function update($id)
    {
        $result = $this->orders()->update($this->id($id), $this->request()->post->all(), Auth::id());

        if (!$result['ok']) {
            $this->failure($result);
        }

        Flash::add('success', 'flash_order_saved');
        $this->json(['ok' => true, 'redirect' => $this->listUrl()]);
    }

    public function destroy($id)
    {
        $result = $this->orders()->delete($this->id($id), Auth::id());

        if (!$result['ok']) {
            $this->json(['ok' => false, 'message' => $this->text((string) $result['error'])], 422);
        }

        Flash::add('success', 'flash_order_deleted');
        $this->json(['ok' => true, 'redirect' => '/admin/orders']);
    }

    public function retryShipment($id, $shipment)
    {
        $ok = $this->orders()->retryShipment($this->id($id), $this->id($shipment));

        $this->json(['ok' => $ok, 'message' => $this->text($ok ? 'flash_order_shipment_retry' : 'error_order_shipment_retry')], $ok ? 200 : 422);
    }

    /** The refund button of the payments block: the money goes back through the gateway; the order itself is not touched. */
    public function refundPayment($id, $payment)
    {
        // An empty amount = everything that is left; otherwise "12", "12.5", "12,50": more than zero, up to two decimals.
        $raw = trim(str_replace(',', '.', $this->request()->post->string('amount')));

        if ($raw !== '' && (preg_match('/^\d{1,10}(\.\d{1,2})?$/', $raw) !== 1 || \App\Support\Money::cents($raw) <= 0)) {
            $this->json(['ok' => false, 'message' => $this->text('error_order_payment_refund_amount')], 422);
        }

        try {
            $this->make(\App\Payment\PaymentService::class)->refundOfOrder($this->id($id), $this->id($payment), Auth::id(), $raw !== '' ? \App\Support\Money::cents($raw) : null);
        } catch (\InvalidArgumentException $e) {
            $this->json(['ok' => false, 'message' => $this->text('error_order_payment_refund_amount')], 422);
        } catch (\Throwable $e) {
            error_log('Refund failed: ' . $e->getMessage());
            $this->json(['ok' => false, 'message' => $this->text('error_order_payment_refund')], 422);
        }

        $this->json(['ok' => true, 'message' => $this->text('flash_order_payment_refunded')]);
    }

    /** SKUs for the "add a product" search. */
    public function products()
    {
        $this->json(['rows' => $this->orders()->products($this->request()->query->string('q'))]);
    }

    /** "Sync waybills": asks the carriers about every waybill that is not final yet. */
    public function sync()
    {
        $stats = $this->make(TrackingService::class)->syncDue(TrackingService::MAX_BATCH_TOTAL, true);

        if ($stats['errors'] > 0 && $stats['checked'] === 0) {
            Flash::add('error', 'flash_orders_sync_failed');
        } elseif ($stats['checked'] === 0) {
            Flash::add('info', 'flash_orders_sync_none');
        } else {
            Flash::add('success', $stats['changed'] > 0 ? 'flash_orders_synced_changed' : 'flash_orders_synced');
        }

        $this->redirect('/admin/orders');
    }

    /** The status of one waybill (the button of the order page). */
    public function syncShipment($id, $shipment)
    {
        $stats = $this->make(TrackingService::class)->syncShipment($this->id($id), $this->id($shipment));
        $ok = $stats['checked'] > 0;

        $this->json(['ok' => $ok, 'message' => $this->text($ok ? 'flash_order_shipment_synced' : ($stats['errors'] > 0 ? 'error_order_shipment_sync_failed' : 'error_order_shipment_sync_none'))], $ok ? 200 : 422);
    }

    /** Prints the waybill: the file comes from the carrier's plugin through the server and is shown to the administrator only. */
    public function label($id, $shipment)
    {
        try {
            $label = $this->make(TrackingService::class)->label($this->id($id), $this->id($shipment));
        } catch (\OutOfBoundsException $e) {
            $this->notFound();
        } catch (\Throwable $e) {
            error_log('Label failed: ' . $e->getMessage());
            http_response_code(502);
            header('Content-Type: text/plain; charset=utf-8');
            echo $this->text('error_order_label_failed');
            exit;
        }

        header('Content-Type: ' . $label->contentType);
        header('Content-Disposition: inline; filename="waybill-' . $this->id($shipment) . '.' . $label->extension() . '"');
        header('Content-Length: ' . strlen($label->bytes));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
        echo $label->bytes;
        exit;
    }

    // ---------------------------------------------------------------- inside

    /** @param array<string,mixed>|null $order @param array<string,mixed> $values @param array<string,string> $errors */
    private function fragment(?array $order, array $values, array $errors): void
    {
        $service = $this->orders();
        $currency = $this->make(\App\Services\CurrencyService::class)->current();

        $this->view('admin/orders/_modal', [
            'order' => $order,
            'v' => $values,
            'errors' => $errors,
            'methods' => $service->methods(),
            'statuses' => $order !== null ? $order['choices'] : OrderStatus::ALL,
            'country_options' => $this->make(\App\Services\CountryOptionsService::class)->options($this->make('locale')->getLocale(), [(string) ($values['country'] ?? '')]),
            'payments' => $order !== null ? $this->make(\App\Payment\PaymentService::class)->forOrder($order['id']) : [],
            'badges' => $this->badges(),
            'delivery_badges' => array_combine(\App\Delivery\TrackingStatus::ALL, array_map(fn (string $t): string => \App\Delivery\TrackingStatus::badge($t), \App\Delivery\TrackingStatus::ALL)),
            'can_edit' => $order === null || $order['editable'],
            'currency' => $currency,
            'limits' => [
                'name' => OrderAdminService::NAME_MAX, 'email' => OrderAdminService::EMAIL_MAX, 'address' => OrderAdminService::ADDRESS_MAX,
                'comment' => OrderAdminService::COMMENT_MAX, 'quantity' => OrderAdminService::MAX_QUANTITY,
            ],
        ]);
    }

    /** @return array<string,string> status => Tailwind classes of its badge */
    private function badges(): array
    {
        return array_combine(OrderStatus::ALL, array_map(fn (string $s): string => OrderStatus::badge($s), OrderStatus::ALL));
    }

    /** The form values of a stored order (lines are those of the order). @return array<string,mixed> */
    private function valuesOf(array $order): array
    {
        return [
            'customer_name' => (string) $order['customer_name'], 'customer_email' => (string) ($order['customer_email'] ?? ''), 'customer_phone' => (string) ($order['customer_phone'] ?? ''),
            'country' => (string) ($order['country'] ?? ''), 'shipping_address' => (string) ($order['shipping_address'] ?? ''), 'comment' => (string) ($order['comment'] ?? ''),
            'delivery_method_id' => '', 'delivery_cost' => (string) $order['delivery_cost'], 'payment_method_id' => (string) ($order['payment_method_id'] ?? ''), 'status' => $order['status'],
            'items' => $order['items'],
        ];
    }

    /** @param array<string,mixed> $result */
    private function failure(array $result): never
    {
        $errors = [];

        foreach ($result['errors'] as $field => $key) {
            $errors[$field] = $this->text($key, $result['params'][$field] ?? []);
        }

        $this->json(['ok' => false, 'errors' => $errors], 422);
    }

    private function listUrl(): string
    {
        $ref = $this->request()->header('Referer');
        $path = parse_url($ref, PHP_URL_PATH);
        $query = parse_url($ref, PHP_URL_QUERY);

        return $path === '/admin/orders' ? '/admin/orders' . ($query ? '?' . $query : '') : '/admin/orders';
    }

    private function id(mixed $value): int
    {
        return is_string($value) && ctype_digit($value) && strlen($value) <= 18 ? (int) $value : 0;
    }

    private function orders(): OrderAdminService
    {
        return $this->make(OrderAdminService::class);
    }

    /** @param array<string,scalar> $params */
    private function text(string $key, array $params = []): string
    {
        return (string) $this->make('translator')->trans($key, $params);
    }
}
