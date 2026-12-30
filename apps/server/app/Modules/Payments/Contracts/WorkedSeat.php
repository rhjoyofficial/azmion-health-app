<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use Carbon\CarbonImmutable;

/** From when to when one doctor was on duty. */
final readonly class WorkedSeat
{
    public function __construct(
        public string $doctorId,
        public CarbonImmutable $from,
        public CarbonImmutable $to,
    ) {}
}
