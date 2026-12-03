<?php

namespace App\Delivery;

/**
 * The common language of delivery statuses. Every carrier plugin translates ITS statuses into one of these;
 * the core never knows the codes of a particular carrier. The readable text of the carrier itself is kept next to it.
 */
final class TrackingStatus
{
    public const CREATED = 'created';       // the waybill exists, the parcel has not been handed over yet
    public const IN_TRANSIT = 'in_transit'; // on the way (including "out for delivery")
    public const ARRIVED = 'arrived';       // waits for the recipient (a branch, a parcel locker)
    public const DELIVERED = 'delivered';   // received by the recipient
    public const RETURNING = 'returning';   // refused / not collected, goes back to the sender
    public const RETURNED = 'returned';     // back at the sender
    public const CANCELLED = 'cancelled';   // the waybill was cancelled or deleted at the carrier
    public const UNKNOWN = 'unknown';       // the carrier does not know the number (yet)

    public const ALL = [self::CREATED, self::IN_TRANSIT, self::ARRIVED, self::DELIVERED, self::RETURNING, self::RETURNED, self::CANCELLED, self::UNKNOWN];

    /** No more changes are expected: the shipment is no longer polled. */
    public const FINAL = [self::DELIVERED, self::RETURNED, self::CANCELLED];

    public static function isValid(string $status): bool
    {
        return in_array($status, self::ALL, true);
    }

    public static function isFinal(?string $status): bool
    {
        return $status !== null && in_array($status, self::FINAL, true);
    }

    public static function badge(?string $status): string
    {
        return match ($status) {
            self::DELIVERED => 'bg-green-100 text-green-800',
            self::IN_TRANSIT => 'bg-sky-100 text-sky-800',
            self::ARRIVED => 'bg-indigo-100 text-indigo-800',
            self::RETURNING, self::RETURNED => 'bg-amber-100 text-amber-800',
            self::CANCELLED => 'bg-red-100 text-red-800',
            default => 'bg-slate-100 text-slate-700',
        };
    }
}
