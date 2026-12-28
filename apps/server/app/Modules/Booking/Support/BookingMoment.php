<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use Carbon\CarbonImmutable;

/** When a confirmed booking starts, and what decides whether its reminder of now is still to be told. */
final readonly class BookingMoment
{
    public function __construct(
        public string $id,
        public CarbonImmutable $start,
        /** When it was confirmed the first time. */
        public ?CarbonImmutable $confirmedAt,
        /** How often it was moved: away and back is another state than never moved. */
        public int $moves,
    ) {}
}
