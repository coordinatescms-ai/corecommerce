<?php

declare(strict_types=1);

namespace Modules\Mailer\Marketing;

/**
 * Reads what the mail services (Brevo, SendGrid) tell us about sent letters and turns it into three words:
 *   bounced      the address does not exist / the service refuses it for good (a "hard" bounce, invalid address, blocked)
 *   complained   the person pressed "this is spam"
 *   unsubscribed the person used the unsubscribe link of the mail service
 * Everything else (delivered, opened, clicked, deferred, soft bounce ...) is ignored: it changes nothing about who may be mailed.
 */
final class Webhooks
{
    public const PROVIDERS = ['brevo', 'sendgrid'];
    public const MAX_BODY = 1048576;
    public const MAX_EVENTS = 1000;

    /**
     * @return list<array{email:string,action:string,reason:string}>|null null = the body is not valid JSON of that service
     */
    public static function parse(string $provider, string $body): ?array
    {
        $data = json_decode($body, true);

        if (!is_array($data)) {
            return null;
        }

        $events = array_is_list($data) ? $data : [$data];
        $out = [];

        foreach (array_slice($events, 0, self::MAX_EVENTS) as $event) {
            if (!is_array($event) || !is_string($event['email'] ?? null)) {
                continue;
            }

            $action = $provider === 'brevo' ? self::brevo($event) : self::sendgrid($event);

            if ($action !== null) {
                $out[] = ['email' => $event['email'], 'action' => $action, 'reason' => self::reason($event, $provider)];
            }
        }

        return $out;
    }

    private static function brevo(array $e): ?string
    {
        $name = preg_replace('/[^a-z]/', '', strtolower((string) ($e['event'] ?? '')));

        return match ($name) {
            'hardbounce', 'blocked', 'invalidemail', 'invalid' => 'bounced',
            'spam', 'complaint' => 'complained',
            'unsubscribed', 'unsubscribe' => 'unsubscribed',
            default => null,
        };
    }

    private static function sendgrid(array $e): ?string
    {
        $name = strtolower((string) ($e['event'] ?? ''));
        $reason = strtolower((string) ($e['reason'] ?? ''));

        return match ($name) {
            // type "blocked" is a temporary refusal of the receiving server; only a real bounce is final
            'bounce' => strtolower((string) ($e['type'] ?? 'bounce')) === 'blocked' ? null : 'bounced',
            'spamreport' => 'complained',
            'unsubscribe', 'group_unsubscribe' => 'unsubscribed',
            'dropped' => str_contains($reason, 'spam reporting') ? 'complained' : (str_contains($reason, 'unsubscribed address') ? 'unsubscribed' : (str_contains($reason, 'bounced address') || str_contains($reason, 'invalid') ? 'bounced' : null)),
            default => null,
        };
    }

    private static function reason(array $e, string $provider): string
    {
        $parts = [$provider, (string) ($e['event'] ?? '')];
        $why = (string) ($e['reason'] ?? '');

        if ($why !== '') {
            $parts[] = $why;
        }

        return mb_substr(implode(': ', array_filter($parts, fn ($p) => $p !== '')), 0, 190);
    }

    public static function pem(string $base64Key): string
    {
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split($base64Key, 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    /** Is this a usable elliptic-curve public key (the kind SendGrid gives)? */
    public static function validKey(string $base64Key): bool
    {
        if (!preg_match('/^[A-Za-z0-9+\/]+={0,2}$/', $base64Key)) {
            return false;
        }

        $key = @openssl_pkey_get_public(self::pem($base64Key));

        if ($key === false) {
            return false;
        }

        $details = openssl_pkey_get_details($key);

        return is_array($details) && ($details['type'] ?? null) === OPENSSL_KEYTYPE_EC;
    }

    /** SendGrid "signed event webhook": ECDSA over timestamp + raw body. */
    public static function sendgridSignatureValid(string $base64Key, string $timestamp, string $body, string $signatureBase64): bool
    {
        $signature = base64_decode($signatureBase64, true);

        if ($signature === false || $signature === '' || $timestamp === '' || !self::validKey($base64Key)) {
            return false;
        }

        return openssl_verify($timestamp . $body, $signature, self::pem($base64Key), OPENSSL_ALGO_SHA256) === 1;
    }
}
