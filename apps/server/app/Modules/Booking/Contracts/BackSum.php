<?php

declare(strict_types=1);

namespace App\Modules\Booking\Contracts;

use Carbon\CarbonImmutable;

/** The money that goes back for one booking. */
final readonly class BackSum
{
    /**
     * @param  int  $backTaka  decided; the wallet part is in it. A new try for the same money counts once
     * @param  int  $nettedTaka  closed an open due of the booking, beside what comes back
     * @param  bool  $isAsked  a row still waits for a second person; it is in no sum
     * @param  bool  $isGiven  all of it has arrived
     */
    public function __construct(
        public int $backTaka,
        public int $walletTaka,
        public int $nettedTaka,
        public bool $isAsked,
        public bool $isGiven,
        public ?string $reason,
        public ?CarbonImmutable $decidedAt,
    ) {}
}
