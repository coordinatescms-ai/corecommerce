<?php

declare(strict_types=1);

namespace Modules\Mailer\Api;

use App\Mail\MailMessage;
use App\Mail\MailResult;
use App\Services\MailSettingsService;
use Modules\Mailer\MailerSettings;

/**
 * Sends a letter to an HTTP mail service. The request goes only to the fixed address of the driver (HTTPS, no redirects);
 * for development .env may name another address with MAILER_<CODE>_URL, and only a loopback host may use plain http.
 * The key is never part of an error text.
 */
final class ApiTransport
{
    public const TIMEOUT = 15;
    public const MAX_RESPONSE = 65536;

    /** @var callable|null fn(string $url, list<string> $headers, string $json): array{0:int,1:string} replaces the network (tests) */
    private $http;

    public function __construct(private MailerSettings $settings, private MailSettingsService $mail, ?callable $http = null)
    {
        $this->http = $http;
    }

    public function send(ApiDriverInterface $driver, MailMessage $message): MailResult
    {
        $via = $driver->code();
        $key = $this->settings->apiKey();
        $sender = $this->mail->sender();

        if ($key === '') {
            return new MailResult(false, 'mailer_error_api_key_missing', 'module', $via);
        }

        if ($sender['address'] === '') {
            return new MailResult(false, 'error_mail_no_sender', 'module', $via);
        }

        $url = self::endpoint($driver);
        $line = static fn (string $v): string => trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $v) ?? '');
        $clean = new MailMessage($message->to, $line($message->subject), $message->text, $message->html, $message->only, $message->immediate, null, [], $message->headers);

        try {
            $json = json_encode($driver->payload($clean, $sender['address'], $line($sender['name'])), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            [$status, $body] = $this->http !== null ? ($this->http)($url, $driver->headers($key), $json) : $this->curl($url, $driver->headers($key), $json);
        } catch (\Throwable $e) {
            error_log('Mail via ' . $via . ' failed: ' . str_replace($key, '***', $e->getMessage()));

            return new MailResult(false, str_replace($key, '***', $via . ': ' . $e->getMessage()), 'module', $via);
        }

        if ($status === $driver->successStatus() || ($status >= 200 && $status < 300)) {
            return new MailResult(true, null, 'module', $via);
        }

        $reason = mb_substr(trim(preg_replace('/\s+/', ' ', str_replace($key, '***', $driver->reason($body))) ?? ''), 0, 300);
        $error = $via . ': HTTP ' . $status . ($reason !== '' ? ' ' . $reason : '');
        error_log('Mail via ' . $error);

        return new MailResult(false, $error, 'module', $via);
    }

    /** The address letters are posted to: the driver's own, or the development override. */
    public static function endpoint(ApiDriverInterface $driver): string
    {
        $override = $_ENV['MAILER_' . strtoupper($driver->code()) . '_URL'] ?? getenv('MAILER_' . strtoupper($driver->code()) . '_URL');

        if (is_string($override) && $override !== '') {
            $parts = parse_url($override);
            $host = is_array($parts) ? ($parts['host'] ?? '') : '';
            $scheme = is_array($parts) ? ($parts['scheme'] ?? '') : '';

            if ($scheme === 'https' || ($scheme === 'http' && in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true))) {
                return $override;
            }
        }

        return $driver->endpoint();
    }

    /** @return array{0:int,1:string} */
    private function curl(string $url, array $headers, string $json): array
    {
        $loopback = str_starts_with($url, 'http://');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json', 'Accept: application/json'], $headers),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_PROTOCOLS => $loopback ? CURLPROTO_HTTP : CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_MAXFILESIZE => self::MAX_RESPONSE,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($raw === false) {
            throw new \RuntimeException($error !== '' ? (string) preg_replace('~https?://\S+~', '[url]', $error) : 'request failed');
        }

        return [$status, substr((string) $raw, 0, self::MAX_RESPONSE)];
    }
}
