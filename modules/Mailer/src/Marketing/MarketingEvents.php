<?php

declare(strict_types=1);

namespace Modules\Mailer\Marketing;

use App\Orders\OrderEvents;
use App\Support\Queue\DatabaseQueue;
use App\Users\UserEvents;
use App\View\Slots;
use CoreCommerce\Core\Application;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\Hooks\HookService;

/**
 * Where the module meets the shop: it listens to the events of the core (a checkout, a registration, the profile box) and fills the
 * template slots with the subscription forms. A form is shown only when the administrator switched it on.
 */
final class MarketingEvents
{
    public const FIELD = 'marketing_consent';

    public function __construct(private MarketingSettings $settings, private DatabaseQueue $queue, private FormGuard $guard, private ?Turnstile $turnstile = null)
    {
    }

    public function listen(HookService $hooks): void
    {
        $hooks->add(OrderEvents::PLACED, fn (int $orderId) => $this->onOrder($orderId));
        $hooks->add(UserEvents::REGISTERED, fn (int $userId, string $email, array $input) => $this->onRegistered($email, $input));
        $hooks->add(UserEvents::MARKETING_CHANGED, fn (int $userId, string $email, bool $optIn) => $this->onProfile($email, $optIn));
        Slots::add('footer', fn (array $c) => $this->settings->formEnabled('footer') ? $this->render('footer', ['token' => $this->guard->token(), 'ts_site' => $this->turnstile !== null && $this->turnstile->enabled() ? $this->turnstile->siteKey() : '', 'ts_script' => Turnstile::SCRIPT]) : '');
        Slots::add('checkout_consent', fn (array $c) => $this->settings->formEnabled('checkout') ? $this->render('checkout', []) : '');
        Slots::add('register_consent', fn (array $c) => $this->settings->formEnabled('register') ? $this->render('register', []) : '');
    }

    private function ticked(array $input): bool
    {
        return ($input[self::FIELD] ?? '') === '1';
    }

    /** Quick and safe inside the transaction of the order: one read and one insert into the queue. */
    private function onOrder(int $orderId): void
    {
        if (!$this->settings->formEnabled('checkout') || !$this->ticked(\CoreCommerce\Core\Http\Request::fromGlobals()->post->all())) {
            return;
        }

        try {
            $orders = Connection::getQuotedTableName('orders');
            $stmt = Connection::getInstance()->prepare("SELECT customer_email, locale FROM {$orders} WHERE id = ?");
            $stmt->execute([$orderId]);
            $order = $stmt->fetch(\PDO::FETCH_ASSOC);

            if ($order && trim((string) $order['customer_email']) !== '') {
                $this->push((string) $order['customer_email'], (string) $order['locale'], 'checkout');
            }
        } catch (\Throwable $e) {
            error_log('Subscription from the checkout was not queued: ' . $e->getMessage());
        }
    }

    private function onRegistered(string $email, array $input): void
    {
        if ($this->settings->formEnabled('register') && $this->ticked($input)) {
            $this->push($email, '', 'register');
        }
    }

    /** The box of the profile is the customer's own explicit choice: it is followed even when the registration form has no box. */
    private function onProfile(string $email, bool $optIn): void
    {
        try {
            $optIn ? $this->push($email, '', 'profile') : $this->queue->push(SubscriptionJob::JOB, ['action' => 'unsubscribe', 'email' => $email]);
        } catch (\Throwable $e) {
            error_log('Subscription from the profile was not queued: ' . $e->getMessage());
        }
    }

    private function push(string $email, string $locale, string $source): void
    {
        $this->queue->push(SubscriptionJob::JOB, [
            'action' => 'request', 'email' => $email, 'source' => $source, 'ip' => \App\Security\ClientIp::current(),
            'locale' => $locale !== '' ? $locale : (string) Application::getInstance()->make('translator')->getLocale(),
        ]);
    }

    private function render(string $slot, array $data): string
    {
        return Application::getInstance()->make(\CoreCommerce\Core\View\TwigEngine::class)->getTwig()->render('@mailer/slots/' . $slot . '.twig', $data + ['honeypot' => FormGuard::HONEYPOT, 'time_field' => FormGuard::FIELD, 'field' => self::FIELD]);
    }
}
