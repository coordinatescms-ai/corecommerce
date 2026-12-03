<?php

namespace App\Controllers;

use App\Payment\Exceptions\IgnoredNotificationException;
use App\Payment\Exceptions\InvalidNotificationException;
use App\Payment\GatewayRegistry;
use App\Payment\PaymentService;
use App\Security\CspPolicy;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Security\Auth;
use CoreCommerce\Core\Http\Session;

/**
 * Online payment, the buyer's and the gateway's side:
 *   GET  /checkout/pay           right after the order is placed (the order id is in the session)
 *   POST /payment/pay/{id}       pay (again): the buyer's own order, or the one just placed in this session
 *   GET|POST /payment/return/{token}  the buyer is back: shows what the DATABASE says, never what the address says
 *   POST /payment/webhook/{gateway}   the gateway reports the result (no CSRF token possible; the gateway's signature protects it)
 */
class PaymentController extends BaseController
{
    public const SESSION_ORDER = 'order_pay';
    private const BODY_MAX = 65536;

    public function start()
    {
        $this->session();
        $id = $_SESSION[self::SESSION_ORDER] ?? null;

        if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
            $this->redirect('/');

            return;
        }

        $this->launch((int) $id);
    }

    public function pay($id)
    {
        $this->session();
        $id = (string) $id;
        $orderId = ctype_digit($id) && strlen($id) <= 18 ? (int) $id : 0;

        if (!$this->mayPay($orderId)) {
            $this->notFound();

            return;
        }

        $this->launch($orderId);
    }

    public function returned($token)
    {
        $service = $this->service();
        $orderId = $service->orderFromToken((string) $token);
        $order = $orderId !== null ? $service->order($orderId) : null;

        if ($order === null) {
            $this->notFound();

            return;
        }

        $this->session();
        $service->refresh($order['id']);   // the webhook may be late or lost: ask the gateway once
        $order = $service->order($order['id']);
        $latest = $service->latest($order['id']);
        $state = match (true) {
            $order['status'] !== 'awaiting_payment' && $latest !== null && in_array($latest['status'], ['paid', 'refunded'], true) => 'paid',
            $order['status'] !== 'awaiting_payment' => 'closed',
            $latest !== null && $latest['status'] === 'failed' => 'failed',
            default => 'pending',
        };

        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        $this->view('payment_return', [
            'order_number' => $order['id'],
            'state' => $state,
            'can_retry' => $service->canPay($order) && $this->mayPay($order['id']),
        ]);
    }

    public function webhook($gateway)
    {
        $code = (string) $gateway;
        $registry = $this->make(GatewayRegistry::class);

        $request = $this->request();

        if (!$request->isPost() || !$registry->isOnline($code)) {
            $this->plain(!$request->isPost() ? 405 : 404, 'Not found');

            return;
        }

        $raw = (string) file_get_contents('php://input', false, null, 0, self::BODY_MAX + 1);

        if (strlen($raw) > self::BODY_MAX) {
            $this->plain(413, 'Too large');

            return;
        }

        $post = $request->post->strings();
        $headers = [];

        foreach ($request->server->all() as $key => $value) {
            if (is_string($value) && str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
            }
        }

        try {
            $report = $registry->get($code)->parseNotification($raw, $post, $headers);
        } catch (IgnoredNotificationException) {
            $this->plain(200, 'OK');   // genuine, but not about a payment: answered so the gateway does not repeat it

            return;
        } catch (InvalidNotificationException $e) {
            error_log("Payment webhook of \"{$code}\" refused: " . $e->getMessage());
            $this->plain(400, 'Invalid');

            return;
        }

        try {
            $result = $this->service()->apply($code, $report);
        } catch (\Throwable $e) {
            error_log("Payment webhook of \"{$code}\" failed: " . $e->getMessage());
            $this->plain(500, 'Error');   // the gateway repeats the notification later

            return;
        }

        if ($result === 'unknown' || $result === 'mismatch') {
            error_log("Payment webhook of \"{$code}\": reference {$report->reference} → {$result}.");
        }

        $this->plain(200, 'OK');
    }

    // ---------------------------------------------------------------- inside

    private function launch(int $orderId): void
    {
        $service = $this->service();
        $order = $service->order($orderId);

        if ($order === null || !$this->mayPay($orderId)) {
            $this->notFound();

            return;
        }

        if (!$service->canPay($order)) {
            // already paid, cancelled, or the gateway cannot take it now: the page tells the state
            $this->redirect('/payment/return/' . $service->returnToken($orderId));

            return;
        }

        try {
            $action = $service->begin($orderId);
        } catch (\Throwable $e) {
            error_log("Payment of order #{$orderId} was not started: " . $e->getMessage());
            http_response_code(502);
            header('Cache-Control: no-store');
            $this->view('payment_return', ['order_number' => $orderId, 'state' => 'error', 'can_retry' => true]);

            return;
        }

        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');

        if ($action->method === 'GET') {
            header('Location: ' . $action->url, true, 303);

            return;
        }

        $this->allowFormTarget($service->gatewayOf($order)?->formOrigins() ?? []);
        $this->view('payment_redirect', ['action' => $action]);
    }

    /** The order of this session or of the logged-in owner: nobody else can start a payment (no IDOR by order number). */
    private function mayPay(int $orderId): bool
    {
        if ($orderId <= 0) {
            return false;
        }

        if ((int) ($_SESSION[self::SESSION_ORDER] ?? 0) === $orderId) {
            return true;
        }

        $order = $this->service()->order($orderId);

        return $order !== null && $order['user_id'] !== null && Auth::check() && (int) Auth::id() === $order['user_id'];
    }

    /** The CSP header is sent before the plugins are known: the payment page sends it again with the gateway's address allowed in "form-action". */
    private function allowFormTarget(array $origins): void
    {
        $csp = $this->make(CspPolicy::class);

        foreach ($origins as $origin) {
            $csp->allow('form-action', $origin);
        }

        foreach (headers_list() as $line) {
            if (stripos($line, 'Content-Security-Policy') === 0) {
                header(trim(explode(':', $line, 2)[0]) . ': ' . $csp->build(), true);
            }
        }
    }

    private function plain(int $status, string $text): void
    {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        echo $text;
    }

    private function session(): void
    {
        Session::start();
    }

    private function service(): PaymentService
    {
        return $this->make(PaymentService::class);
    }
}
