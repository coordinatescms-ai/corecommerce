<?php

namespace App\Support\Queue;

/** Marker for exceptions after which retrying is pointless (for example a rejected waybill). */
interface UnrecoverableJobInterface extends \Throwable
{
}
