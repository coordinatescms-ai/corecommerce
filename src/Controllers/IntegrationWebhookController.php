<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Integration\InvalidWebhookException;
use App\Integration\WebhookReceiverRegistry;
use App\Integration\WebhookRequest;
use App\Security\ClientIp;
use App\Support\RateLimit\RateLimiter;
use CoreCommerce\Controllers\BaseController;

/**
 *   POST /integrations/webhook/{channel}   an outside system (WMS, ERP, accounting) calls the shop
 *
 * No CSRF token is possible here: the receiver of the channel checks the signature. The core limits the size of the body and counts refused calls
 * per address (a right call never slows a sender down). A channel nobody registered answers 404.
 */
class IntegrationWebhookController extends BaseController
{
    private const BODY_MAX = 1048576;
    private const FAIL_LIMIT = 30;
    private const FAIL_WINDOW = 60;

    public function receive($channel)
    {
        $code = (string) $channel;
        $request = $this->request();
        $receiver = preg_match(WebhookReceiverRegistry::CHANNEL_PATTERN, $code) === 1 ? $this->make(WebhookReceiverRegistry::class)->get($code) : null;

        if (!$request->isPost() || $receiver === null) {
            $this->plain(!$request->isPost() ? 405 : 404, 'Not found');

            return;
        }

        $ip = ClientIp::current();
        $limiter = $this->make(RateLimiter::class);

        if ($limiter->blocked('webhook:fail', $ip, self::FAIL_LIMIT, self::FAIL_WINDOW)) {
            $this->plain(429, 'Too many requests');

            return;
        }

        $raw = (string) file_get_contents('php://input', false, null, 0, self::BODY_MAX + 1);

        if (strlen($raw) > self::BODY_MAX) {
            $this->plain(413, 'Too large');

            return;
        }

        $headers = [];

        foreach ($request->server->all() as $key => $value) {
            if (is_string($value) && str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
            }
        }

        if (isset($_SERVER['CONTENT_TYPE']) && is_string($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }

        try {
            $response = $receiver->handle(new WebhookRequest($code, $raw, $headers, $request->query->all(), $ip));
        } catch (InvalidWebhookException $e) {
            $limiter->fail('webhook:fail', $ip, self::FAIL_WINDOW);
            \App\Logging\Logger::default()->warning("Webhook of \"{$code}\" refused", ['reason' => $e->getMessage(), 'ip' => $ip]);
            $this->plain($e->status(), 'Refused');

            return;
        } catch (\Throwable $e) {
            \App\Logging\Logger::default()->error("Webhook of \"{$code}\" failed", ['exception' => $e]);
            $this->plain(500, 'Error');   // the sender repeats the call later

            return;
        }

        http_response_code($response->status);
        header('Content-Type: ' . $response->contentType);
        header('Cache-Control: no-store');
        echo $response->body;
    }

    private function plain(int $status, string $text): void
    {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        echo $text;
    }
}
