<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Contracts\EarningHolds;

/** Until complaints are there (WP-15) nothing holds a share back. */
final class NoEarningHolds implements EarningHolds
{
    public function of(string $bookingId): bool
    {
        return false;
    }
}
