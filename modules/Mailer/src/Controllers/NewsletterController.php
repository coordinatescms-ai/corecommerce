<?php

declare(strict_types=1);

namespace Modules\Mailer\Controllers;

use CoreCommerce\Controllers\BaseController;
use Modules\Mailer\Marketing\FormGuard;
use Modules\Mailer\Marketing\MarketingSettings;
use Modules\Mailer\Marketing\Subscribers;
use Modules\Mailer\Marketing\SubscriptionJob;

/**
 * Public pages of the subscription: the form, the confirmation page and the unsubscribe page.
 * A link in a letter only SHOWS a page with a button: mail programs and virus scanners open links by themselves and must not subscribe
 * or unsubscribe anybody. The change is made by the button (POST). The only exception is the "one-click" address that mail programs
 * call by themselves (RFC 8058); it has its own secret token.
 */
class NewsletterController extends BaseController
{
    public const WEBHOOK_PATTERN = '#^/newsletter/webhook/(brevo|sendgrid)/[a-f0-9]{40}$#';
    public const ONE_CLICK_PATTERN = '#^/newsletter/one-click/[A-Za-z0-9_-]{43}$#';

    public function subscribe()
    {
        $this->make(\Modules\Mailer\MailLocales::class)->ensurePageLanguage();
        $settings = $this->make(MarketingSettings::class);

        if (!$settings->formEnabled('footer')) {
            $this->notFound();
        }

        $email = $this->request()->post->string('email');

        // A wrong or empty address is told to the person at once (a robot learns nothing from it: no list information is given).
        if (!\App\Mail\MailMessage::isValidRecipient(strtolower(trim($email))) || strlen(trim($email)) > 190) {
            $this->show('result', 422, 'newsletter_error_title', 'newsletter_error_email');

            return;
        }

        // A robot gets the same friendly answer as a person, but nothing is saved or sent.
        if (!$this->make(FormGuard::class)->passes($this->request()->post->all())) {
            $this->show('result', 200, 'newsletter_pending_title', 'newsletter_pending_text');

            return;
        }

        // Cloudflare Turnstile (only when the administrator turned it on): a real person gets a clear message and can try again.
        $captcha = $this->make(\Modules\Mailer\Marketing\Turnstile::class)->verify($this->request()->post->string(\Modules\Mailer\Marketing\Turnstile::FIELD), \App\Security\ClientIp::current());

        if ($captcha !== \Modules\Mailer\Marketing\Turnstile::OK) {
            $unavailable = $captcha === \Modules\Mailer\Marketing\Turnstile::UNAVAILABLE;
            $this->show('result', $unavailable ? 503 : 422, 'newsletter_error_title', $unavailable ? 'newsletter_error_captcha_unavailable' : 'newsletter_error_captcha');

            return;
        }

        $result = $this->make(SubscriptionJob::class)->signup($email, (string) $this->make('translator')->getLocale(), 'footer', \App\Security\ClientIp::current());

        switch ($result) {
            case 'invalid':
                $this->show('result', 422, 'newsletter_error_title', 'newsletter_error_email');
                break;
            case 'throttled':
                http_response_code(429);
                $this->show('result', 429, 'newsletter_error_title', 'newsletter_error_throttled');
                break;
            case 'confirmed':
                $this->show('result', 200, 'newsletter_done_title', 'newsletter_done_text');
                break;
            default:   // pending, already, wait: the same answer, so nobody can find out who is on the list
                $this->show('result', 200, 'newsletter_pending_title', 'newsletter_pending_text');
        }
    }

    public function confirmPage($token)
    {
        $this->make(\Modules\Mailer\MailLocales::class)->ensurePageLanguage();
        $row = Subscribers::validToken($token) ? $this->subscribers()->findByToken((string) $token) : null;
        $this->show($row !== null && !in_array($row['status'], Subscribers::BLOCKED, true) ? 'confirm' : 'result', 200, 'newsletter_confirm_title', 'newsletter_confirm_text', (string) $token, '/newsletter/confirm/', 'newsletter_confirm_button', true);
    }

    public function confirm($token)
    {
        $this->make(\Modules\Mailer\MailLocales::class)->ensurePageLanguage();
        $ok = $this->subscribers()->confirm((string) $token, \App\Security\ClientIp::current());
        $ok ? $this->show('result', 200, 'newsletter_done_title', 'newsletter_done_text') : $this->show('result', 410, 'newsletter_invalid_title', 'newsletter_invalid_text');
    }

    public function unsubscribePage($token)
    {
        $this->make(\Modules\Mailer\MailLocales::class)->ensurePageLanguage();
        $this->show($this->subscribers()->findByToken((string) $token) !== null ? 'confirm' : 'result', 200, 'newsletter_unsub_title', 'newsletter_unsub_text', (string) $token, '/newsletter/unsubscribe/', 'newsletter_unsub_button', true);
    }

    public function unsubscribe($token)
    {
        $this->make(\Modules\Mailer\MailLocales::class)->ensurePageLanguage();
        $ok = $this->subscribers()->unsubscribe((string) $token);
        $ok ? $this->show('result', 200, 'newsletter_unsubscribed_title', 'newsletter_unsubscribed_text') : $this->show('result', 410, 'newsletter_invalid_title', 'newsletter_invalid_text');
    }

    /** The "List-Unsubscribe-Post" call of a mail program: no page, no CSRF token (the secret is in the address), the body must say so. */
    public function oneClick($token)
    {
        if ($this->request()->post->get('List-Unsubscribe', '') !== 'One-Click') {
            http_response_code(400);

            return;
        }

        http_response_code($this->subscribers()->unsubscribe((string) $token) ? 200 : 404);
    }

    /**
     * The mail service (Brevo / SendGrid) reports bounces, spam complaints and its own unsubscribes. No CSRF token and no session:
     * the secret in the address is the password (a wrong one looks like a page that does not exist). SendGrid can also sign its calls;
     * when its public key is saved, an unsigned or wrongly signed call is refused. The answer is always short and never says who is on the list.
     */
    public function webhook($provider, $secret)
    {
        $settings = $this->make(MarketingSettings::class);
        $stored = $settings->webhookSecret();
        header('Cache-Control: no-store');

        if ($stored === '' || !in_array($provider, \Modules\Mailer\Marketing\Webhooks::PROVIDERS, true) || !hash_equals($stored, (string) $secret)) {
            http_response_code(404);

            return;
        }

        $limit = \Modules\Mailer\Marketing\Webhooks::MAX_BODY;
        $body = (string) file_get_contents('php://input', false, null, 0, $limit + 1);

        if (strlen($body) > $limit) {
            http_response_code(413);

            return;
        }

        $key = $settings->sendgridKey();

        if ($provider === 'sendgrid' && $key !== '' && !\Modules\Mailer\Marketing\Webhooks::sendgridSignatureValid(
            $key,
            (string) ($_SERVER['HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_TIMESTAMP'] ?? ''),
            $body,
            (string) ($_SERVER['HTTP_X_TWILIO_EMAIL_EVENT_WEBHOOK_SIGNATURE'] ?? '')
        )) {
            http_response_code(401);

            return;
        }

        $events = \Modules\Mailer\Marketing\Webhooks::parse((string) $provider, $body);

        if ($events === null) {
            http_response_code(400);

            return;
        }

        $changed = 0;

        foreach ($events as $event) {
            $changed += $this->subscribers()->markFromEvent($event['email'], $event['action'], $event['reason']) ? 1 : 0;
        }

        http_response_code(200);
        header('Content-Type: application/json');
        echo json_encode(['ok' => true]);
    }

    private function show(string $mode, int $status, string $title, string $text, string $token = '', string $action = '', string $button = '', bool $invalidFallback = false): void
    {
        // A page that asks to press a button, for a token that does not exist, becomes the "link is not valid" page.
        if ($invalidFallback && $mode === 'result') {
            $title = 'newsletter_invalid_title';
            $text = 'newsletter_invalid_text';
            $status = 410;
        }

        http_response_code($status);
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        $this->view('@mailer/public/page.twig', ['mode' => $mode, 'title_key' => $title, 'text_key' => $text, 'token' => $token, 'action' => $action, 'button_key' => $button, 'ok' => $status < 400]);
    }

    private function subscribers(): Subscribers
    {
        return $this->make(Subscribers::class);
    }
}
