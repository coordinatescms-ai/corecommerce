<?php

declare(strict_types=1);

namespace Modules\Mailer;

use App\Mail\MailMessage;
use App\Mail\MailTemplateCatalog;
use App\Orders\OrderEvents;
use App\Orders\OrderStatus;
use App\Services\CurrencyService;
use App\Services\Mailer;
use App\Support\CurrencyContext;
use App\Support\Queue\DatabaseQueue;
use App\Support\Queue\JobHandlerInterface;
use CoreCommerce\Core\Application;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\Hooks\HookService;

/**
 * Letters about orders. The core only says what happened (App\Orders\OrderEvents); this class listens and, when the administrator
 * has switched that letter on, puts a job in the queue. The job (it runs in the background, never in the request of the buyer)
 * builds the letter in the language of the order and sends it. Any failure here never touches the order.
 */
final class OrderMails implements JobHandlerInterface
{
    public const JOB = 'mailer.order_mail';

    /** order status => kind of letter */
    private const STATUS_KIND = [
        OrderStatus::SHIPPED => MailTemplateCatalog::ORDER_SHIPPED,
        OrderStatus::DELIVERED => MailTemplateCatalog::ORDER_DELIVERED,
        OrderStatus::CANCELLED => MailTemplateCatalog::ORDER_CANCELLED,
    ];

    public function __construct(private MailerSettings $settings, private DatabaseQueue $queue)
    {
    }

    public function listen(HookService $hooks): void
    {
        $hooks->add(OrderEvents::PLACED, fn (int $orderId) => $this->onEvent($orderId, MailTemplateCatalog::ORDER_PLACED));
        $hooks->add(OrderEvents::STATUS_CHANGED, function (int $orderId, string $from, string $to): void {
            $kind = self::STATUS_KIND[$to] ?? null;

            if ($kind !== null) {
                $this->onEvent($orderId, $kind);
            }
        });
    }

    /** Quick and safe inside the transaction of the order: one settings read and one insert into the queue. */
    private function onEvent(int $orderId, string $kind): void
    {
        try {
            if ($this->settings->sendEnabled($kind)) {
                $this->queue->push(self::JOB, ['order_id' => $orderId, 'kind' => $kind]);
            }
        } catch (\Throwable $e) {
            error_log('Order letter was not queued: ' . $e->getMessage());
        }
    }

    public function handle(array $payload): void
    {
        $kind = (string) ($payload['kind'] ?? '');
        $orderId = (int) ($payload['order_id'] ?? 0);
        $catalog = MailTemplateCatalog::all()[$kind] ?? null;

        if ($catalog === null || !$catalog['toggle'] || $orderId < 1 || !$this->settings->sendEnabled($kind)) {
            return;
        }

        $pdo = Connection::getInstance();
        $orders = Connection::getQuotedTableName('orders');
        $stmt = $pdo->prepare("SELECT * FROM {$orders} WHERE id = ?");
        $stmt->execute([$orderId]);
        $order = $stmt->fetch(\PDO::FETCH_ASSOC);
        $email = $order ? strtolower(trim((string) $order['customer_email'])) : '';

        if (!$order || !MailMessage::isValidRecipient($email)) {
            return;   // no such order, or the buyer left no usable address: nothing to send, nothing to retry
        }

        if ($kind === MailTemplateCatalog::ORDER_CANCELLED && OrderStatus::normalize((string) $order['status']) !== OrderStatus::CANCELLED) {
            return;   // cancelled and put back before the letter was built
        }

        $app = Application::getInstance();
        $translator = $app->make('translator');
        $mailLocales = $app->make(MailLocales::class);
        $locale = $mailLocales->pick((string) $order['locale'], $mailLocales->keysFor($kind), $kind);
        $previous = $translator->getLocale();
        $translator->setLocale($locale);

        try {
            $money = new CurrencyContext($app->make(CurrencyService::class));
            $vars = [
                'name' => trim((string) $order['customer_name']), 'store' => (string) $app->make(\App\Support\StoreInfo::class)->getName(),
                'order' => (string) $orderId, 'total' => $money->format((string) $order['total'], (string) $order['currency']),
                'items' => $kind === MailTemplateCatalog::ORDER_PLACED ? $this->items($orderId, (string) $order['currency'], $money) : '',
                'tracking_line' => $kind === MailTemplateCatalog::ORDER_SHIPPED ? $this->trackingLine($orderId, $translator, $locale) : '',
            ];
            $vars = array_intersect_key($vars, array_flip($catalog['vars']));
            $subject = MailTemplates::fill($translator->trans($catalog['subject'], [], $locale), $vars);
            $text = MailTemplates::fill($translator->trans($catalog['body'], [], $locale), $vars);
            $result = $app->make(Mailer::class)->send($email, $subject, $text, null, null, false, $kind, $vars);
        } finally {
            $translator->setLocale($previous);
        }

        if (!$result['ok']) {
            throw new \RuntimeException((string) $result['error']);   // the queue tries again later
        }
    }

    private function items(int $orderId, string $currency, CurrencyContext $money): string
    {
        $table = Connection::getQuotedTableName('order_items');
        $stmt = Connection::getInstance()->prepare("SELECT name, quantity, line_total FROM {$table} WHERE order_id = ? ORDER BY id LIMIT 100");
        $stmt->execute([$orderId]);

        return implode("\n", array_map(fn (array $r): string => '• ' . $r['name'] . ' × ' . (int) $r['quantity'] . ' — ' . $money->format((string) $r['line_total'], $currency), $stmt->fetchAll(\PDO::FETCH_ASSOC)));
    }

    private function trackingLine(int $orderId, object $translator, string $locale): string
    {
        $table = Connection::getQuotedTableName('order_shipments');
        $stmt = Connection::getInstance()->prepare("SELECT tracking_number FROM {$table} WHERE order_id = ? AND tracking_number IS NOT NULL AND tracking_number <> '' ORDER BY id LIMIT 1");
        $stmt->execute([$orderId]);
        $number = (string) $stmt->fetchColumn();

        return $number === '' ? '' : MailTemplates::fill($translator->trans('mail_order_tracking_line', [], $locale), ['tracking' => $number]);
    }
}
