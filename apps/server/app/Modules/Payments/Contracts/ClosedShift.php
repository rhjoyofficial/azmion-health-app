<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use Carbon\CarbonImmutable;

/** A closed shift with whoever came to it. */
final readonly class ClosedShift
{
    /** @param list<WorkedSeat> $seats a doctor who never came has none */
    public function __construct(
        public string $shiftId,
        public CarbonImmutable $startsAt,
        public CarbonImmutable $endsAt,
        public int $hourlyRateTaka,
        public array $seats,
    ) {}
}
