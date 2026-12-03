<?php

namespace App\Mail;

/**
 * The kinds of letters the shop sends by itself. For each: the values (:name style) that can be put into its text, those that must be
 * there, and the translation keys of the default subject and text. A module that edits letters reads this list; the core only names the kind.
 */
final class MailTemplateCatalog
{
    public const PASSWORD_RESET = 'password_reset';
    public const TEST = 'test';
    public const ORDER_PLACED = 'order_placed';
    public const ORDER_SHIPPED = 'order_shipped';
    public const ORDER_DELIVERED = 'order_delivered';
    public const ORDER_CANCELLED = 'order_cancelled';
    public const MARKETING_CONFIRM = 'marketing_confirm';

    /** @return array<string,array{vars:list<string>,required:list<string>,subject:string,body:string,toggle:bool}> toggle = the administrator chooses whether this letter is sent at all */
    public static function all(): array
    {
        return [
            self::PASSWORD_RESET => ['vars' => ['name', 'store', 'link', 'minutes'], 'required' => ['link'], 'subject' => 'mail_reset_subject', 'body' => 'mail_reset_body', 'toggle' => false],
            self::TEST => ['vars' => ['store', 'time'], 'required' => [], 'subject' => 'mail_test_subject', 'body' => 'mail_test_body', 'toggle' => false],
            self::ORDER_PLACED => ['vars' => ['name', 'store', 'order', 'total', 'items'], 'required' => [], 'subject' => 'mail_order_placed_subject', 'body' => 'mail_order_placed_body', 'toggle' => true],
            self::ORDER_SHIPPED => ['vars' => ['name', 'store', 'order', 'total', 'tracking_line'], 'required' => [], 'subject' => 'mail_order_shipped_subject', 'body' => 'mail_order_shipped_body', 'toggle' => true],
            self::ORDER_DELIVERED => ['vars' => ['name', 'store', 'order', 'total'], 'required' => [], 'subject' => 'mail_order_delivered_subject', 'body' => 'mail_order_delivered_body', 'toggle' => true],
            self::ORDER_CANCELLED => ['vars' => ['name', 'store', 'order', 'total'], 'required' => [], 'subject' => 'mail_order_cancelled_subject', 'body' => 'mail_order_cancelled_body', 'toggle' => true],
            self::MARKETING_CONFIRM => ['vars' => ['store', 'link'], 'required' => ['link'], 'subject' => 'mail_marketing_confirm_subject', 'body' => 'mail_marketing_confirm_body', 'toggle' => false],
        ];
    }

    public static function has(?string $code): bool
    {
        return $code !== null && isset(self::all()[$code]);
    }
}
