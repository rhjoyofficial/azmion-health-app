<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Contracts;

use Carbon\CarbonImmutable;

/**
 * One free time as booking may sell it (plan-WP-11, Interfaces with WP-12): an `open` row of `slots` in the future and
 * inside `booking.max_days_ahead`. The speciality is the row's own and never missing. It names no price: ask FeeLookup.
 */
final readonly class SlotOffer
{
    /** @param  list<string>  $modes  `video`, `audio` */
    public function __construct(
        public string $slotId,
        public string $doctorId,
        public CarbonImmutable $startsAt,
        public CarbonImmutable $endsAt,
        public array $modes,
        public string $specialityId,
    ) {}
}
