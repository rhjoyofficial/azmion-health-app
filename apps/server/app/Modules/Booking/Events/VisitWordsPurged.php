<?php

declare(strict_types=1);

namespace App\Modules\Booking\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** The years of the form or the recording of a booking are over and it is gone. Sent after the commit. What was made from it has to go too; nothing new is to be made. */
final readonly class VisitWordsPurged
{
    use Dispatchable;

    public function __construct(public string $bookingId) {}
}
