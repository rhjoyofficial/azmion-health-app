<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use Carbon\CarbonImmutable;

/** One share with a doctor as plain values (DoctorShares). Names are for the person's own side only. */
final readonly class DoctorShare
{
    /**
     * @param  string  $id  the grant that DoctorShares::endOne() takes
     * @param  string|null  $itemId  null for a share that is not of one item
     * @param  string|null  $sharedByName  null when that person is gone
     * @param  CarbonImmutable  $startedAt  the first day, also of a share that was extended since
     * @param  CarbonImmutable  $endsAt  the last moment as it was given
     * @param  CarbonImmutable|null  $endedAt  null while it lives; else the stop or the last moment, whichever came first
     */
    public function __construct(
        public string $id,
        public string $doctorId,
        public ?string $doctorName,
        public string $scope,
        public ?string $itemId,
        public string $sharedByUserId,
        public ?string $sharedByName,
        public CarbonImmutable $startedAt,
        public CarbonImmutable $endsAt,
        public ?CarbonImmutable $endedAt,
    ) {}
}
