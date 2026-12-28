<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use Carbon\CarbonInterface;

/** Our ids begin with the millisecond they were made in (UUIDv7), so the primary key also serves "since when". */
final class IdTime
{
    /** The smallest id of this moment. */
    public static function first(CarbonInterface $time): string
    {
        $hex = str_pad(dechex((int) $time->getPreciseTimestamp(3)), 12, '0', STR_PAD_LEFT);

        return substr($hex, 0, 8).'-'.substr($hex, 8).'-7000-8000-000000000000';
    }
}
