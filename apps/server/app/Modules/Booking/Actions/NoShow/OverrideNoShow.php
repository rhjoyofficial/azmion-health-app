<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\NoShow;

use App\Models\User;
use LogicException;

/**
 * The office or finance overrules a no-show, with a reason and a new share (plan-WP-12 decision 42).
 */
final class OverrideNoShow
{
    /** @param  'doctor'|'patient'  $party  whose record is overruled */
    public function handle(User $staff, string $bookingId, string $party, int $refundBp, string $reason): void
    {
        throw new LogicException('WP-12b group H builds this');
    }
}
