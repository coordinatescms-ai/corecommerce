<?php

namespace App\Orders;

/**
 * The statuses of an order and what they mean for the goods.
 *  - reserved: the goods are put aside for the order (awaiting payment, new, confirmed, picking); the order can still be edited.
 *  - sold:     the goods have left the warehouse (shipped, delivered, completed).
 *  - free:     the goods are back on the shelf (cancelled, returned); the order is final.
 * A move from one group to another changes the stock (see OrderAdminService): reserved -> sold sells, reserved -> free releases, sold -> free receives back.
 */
final class OrderStatus
{
    public const AWAITING_PAYMENT = 'awaiting_payment';
    public const NEW = 'new';
    public const CONFIRMED = 'confirmed';
    public const PICKING = 'picking';
    public const SHIPPED = 'shipped';
    public const DELIVERED = 'delivered';
    public const COMPLETED = 'completed';
    public const CANCELLED = 'cancelled';
    public const RETURNED = 'returned';

    /** In the order they are shown. */
    public const ALL = [
        self::AWAITING_PAYMENT, self::NEW, self::CONFIRMED, self::PICKING, self::SHIPPED, self::DELIVERED, self::COMPLETED, self::CANCELLED, self::RETURNED,
    ];

    public const RESERVED = [self::AWAITING_PAYMENT, self::NEW, self::CONFIRMED, self::PICKING];
    public const SOLD = [self::SHIPPED, self::DELIVERED, self::COMPLETED];

    /** Statuses of orders made before this list existed. */
    private const LEGACY = ['pending' => self::NEW, 'processing' => self::PICKING, 'paid' => self::CONFIRMED];

    public static function normalize(string $status): string
    {
        return self::LEGACY[$status] ?? $status;
    }

    public static function isValid(string $status): bool
    {
        return in_array($status, self::ALL, true);
    }

    /** A new order waits for payment when the payment goes through an online gateway, otherwise it is simply new. */
    public static function initial(bool $onlinePayment): string
    {
        return $onlinePayment ? self::AWAITING_PAYMENT : self::NEW;
    }

    /** @return 'reserved'|'sold'|'free' */
    public static function stock(string $status): string
    {
        $status = self::normalize($status);

        return in_array($status, self::RESERVED, true) ? 'reserved' : (in_array($status, self::SOLD, true) ? 'sold' : 'free');
    }

    public static function canMove(string $from, string $to): bool
    {
        $from = self::normalize($from);

        if ($from === $to || !self::isValid($to) || !self::isValid($from)) {
            return false;
        }

        return match (self::stock($from)) {
            'reserved' => true,                                              // any other status: even straight to "completed" for a sale over the counter
            'sold' => self::stock($to) === 'sold' || $to === self::RETURNED,  // cancelling shipped goods is a return
            default => false,
        };
    }

    /** What the status list of an order offers: the current status first, then every status it can move to. @return string[] */
    public static function choices(string $current): array
    {
        $current = self::normalize($current);

        return array_values(array_filter(self::ALL, fn (string $s): bool => $s === $current || self::canMove($current, $s)));
    }

    /** Lines, prices and the delivery cost can be changed only while the goods are reserved. */
    public static function editable(string $status): bool
    {
        return self::stock($status) === 'reserved';
    }

    /** An order whose goods have left cannot be deleted: first it must be returned. */
    public static function deletable(string $status): bool
    {
        return self::stock($status) !== 'sold';
    }

    public static function badge(string $status): string
    {
        return match (self::normalize($status)) {
            self::AWAITING_PAYMENT => 'bg-orange-100 text-orange-800',
            self::NEW => 'bg-amber-100 text-amber-800',
            self::CONFIRMED => 'bg-sky-100 text-sky-800',
            self::PICKING => 'bg-violet-100 text-violet-800',
            self::SHIPPED => 'bg-indigo-100 text-indigo-800',
            self::DELIVERED => 'bg-teal-100 text-teal-800',
            self::COMPLETED => 'bg-emerald-100 text-emerald-800',
            self::CANCELLED => 'bg-slate-200 text-slate-700',
            self::RETURNED => 'bg-rose-100 text-rose-800',
            default => 'bg-slate-100 text-slate-700',
        };
    }
}
