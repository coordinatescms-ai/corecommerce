<?php

namespace App\Delivery\Dto;

use App\Delivery\TrackingStatus;

/** The answer of a carrier about one waybill: the common status and the carrier's own words. */
final class TrackingInfo
{
    public readonly string $status;
    public readonly string $text;

    /** @param string $status one of TrackingStatus::ALL (anything else becomes "unknown") */
    public function __construct(string $status, string $text = '')
    {
        $this->status = TrackingStatus::isValid($status) ? $status : TrackingStatus::UNKNOWN;
        $this->text = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text) ?? ''), 0, 255);
    }
}
