<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Modules\Doctors\Enums\DutyAvailability;

/** One seat of a duty shift, as DutySeats read it under its lock. */
final readonly class DutySeat
{
    public function __construct(public string $id, public string $shiftId, public string $doctorId, public DutyAvailability $availability) {}
}
